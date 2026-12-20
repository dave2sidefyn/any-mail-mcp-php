<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Replaces the application files with those of a new release, and puts the old ones back.
 *
 * Everything happens in <app>/.update (same disk, so each step is one rename; never served, see .htaccess):
 *   new/       the extracted release          old/    the replaced files (kept as backup until the next update)
 *   plan.json  exists only while files are being replaced or checked
 *
 * This class uses nothing else of the app: index.php loads the copy in .update/ to roll back when an update was
 * interrupted half way and src/ or vendor/ cannot be trusted.
 */
final class UpdateSwap
{
    public static function dir(string $appDir): string
    {
        return $appDir . '/.update';
    }

    /** @param list<string> $entries top-level files and folders of the release, all present in new/ */
    public static function apply(string $appDir, array $entries): void
    {
        $dir = self::dir($appDir);
        // index.php last: until then the old one answers (with "being updated").
        usort($entries, fn ($a, $b) => [$a === 'index.php', $a] <=> [$b === 'index.php', $b]);
        self::delete($dir . '/old');
        self::delete($dir . '/failed');
        self::mkdir($dir . '/old');
        $plan = [];
        foreach ($entries as $e) {
            $plan[$e] = file_exists($appDir . '/' . $e);
        }
        if (!copy(__FILE__, $dir . '/UpdateSwap.php')) {
            throw new RuntimeException('Cannot write to ' . $dir);
        }
        $json = json_encode($plan, JSON_THROW_ON_ERROR);
        if (file_put_contents($dir . '/plan.tmp', $json) !== strlen($json)) {
            throw new RuntimeException('Cannot write to ' . $dir);
        }
        self::move($dir . '/plan.tmp', $dir . '/plan.json');
        foreach ($plan as $e => $existed) {
            $e = (string) $e;
            $cur = $appDir . '/' . $e;
            if ($existed && is_dir($cur)) {
                self::move($cur, $dir . '/old/' . $e);
            } elseif ($existed) { // files are never missing, not even for a moment
                if (!copy($cur, $dir . '/copy.tmp')) {
                    throw new RuntimeException('Cannot back up ' . $e);
                }
                @chmod($dir . '/copy.tmp', (int) fileperms($cur) & 0777);
                self::move($dir . '/copy.tmp', $dir . '/old/' . $e);
            }
            self::move($dir . '/new/' . $e, $cur);
        }
        self::forgetCompiled($appDir, array_keys($plan));
    }

    /** Puts the old files back. Safe to repeat after an interruption at any point. */
    public static function rollback(string $appDir): void
    {
        $dir = self::dir($appDir);
        $plan = json_decode((string) @file_get_contents($dir . '/plan.json'), true);
        if (!is_array($plan)) {
            throw new RuntimeException('No update to roll back');
        }
        self::mkdir($dir . '/failed');
        foreach ($plan as $e => $existed) {
            $cur = $appDir . '/' . $e;
            $old = $dir . '/old/' . $e;
            if ($existed && !file_exists($old)) {
                continue; // not replaced yet, or back already
            }
            if (file_exists($cur) && (!$existed || is_dir($cur))) {
                $failed = $dir . '/failed/' . $e;
                self::delete($failed);
                self::move($cur, $failed);
            }
            if ($existed) {
                self::move($old, $cur);
            }
        }
        self::forgetCompiled($appDir, array_keys($plan));
        self::finish($appDir);
    }

    /** The files in place are the ones to keep. */
    public static function finish(string $appDir): void
    {
        $dir = self::dir($appDir);
        @unlink($dir . '/plan.json');
        if (is_file($dir . '/plan.json')) {
            throw new RuntimeException('Cannot delete ' . $dir . '/plan.json');
        }
    }

    /** Deletes a file or folder; symbolic links are removed, never followed. */
    public static function delete(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f) {
                self::delete($path . '/' . $f);
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    public static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
    }

    private static function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new RuntimeException('Cannot move ' . basename($from) . ': ' . (error_get_last()['message'] ?? 'unknown error'));
        }
    }

    /** PHP may keep compiled versions of the replaced files in memory (opcache). */
    private static function forgetCompiled(string $appDir, array $entries): void
    {
        clearstatcache(true);
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        $walk = function (string $path, string $asIf) use (&$walk): void {
            if (is_dir($path)) {
                foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f) {
                    $walk($path . '/' . $f, $asIf . '/' . $f);
                }
            } elseif (str_ends_with($path, '.php')) {
                @opcache_invalidate($asIf, true);
            }
        };
        foreach ($entries as $e) {
            $walk($appDir . '/' . $e, $appDir . '/' . $e);
        }
    }
}
