<?php
declare(strict_types=1);

namespace AnyMailMcp;

use ParseError;
use Throwable;
use ZipArchive;

/**
 * Installs a release from the admin area: download, check, replace the application files (see UpdateSwap), ask the new
 * version whether it works, and go back to the old one if not. The data folder is never touched.
 *
 * While files are replaced, index.php answers "being updated" (503). It holds a shared lock on .update.lock during every
 * request; the update waits for an exclusive one, so no request is cut off half way.
 */
final class Updater
{
    private const ROOT = 'any-mail-mcp/';                 // folder inside the release ZIP
    private const MAX_ZIP = 50_000_000;
    private const MAX_UNPACKED = 150_000_000;
    private const MAX_FILES = 20_000;
    private const NEEDED_SPACE = 100_000_000;
    private const WAIT_FOR_REQUESTS = 20;                 // seconds
    private const REQUIRED = ['index.php', '.htaccess', 'composer.json', 'src/McpServer.php', 'src/UpdateSwap.php', 'vendor/autoload.php'];

    private readonly string $appDir;
    private readonly string $dir;

    /** @param resource|null $requestLock the shared lock index.php holds for this request */
    public function __construct(private readonly Config $cfg, private readonly string $base, private $requestLock = null)
    {
        $this->appDir = $cfg->appDir;
        $this->dir = UpdateSwap::dir($cfg->appDir);
    }

    /** Why this server cannot update by itself, or null. */
    public function problem(): ?string
    {
        if (file_exists($this->appDir . '/.git')) {
            return 'This installation is a Git checkout. Update it with Git and Composer.';
        }
        if (!class_exists(ZipArchive::class)) {
            return 'The PHP extension "zip" is missing. Switch it on in your hosting panel.';
        }
        if (!is_resource($this->requestLock)) {
            return 'PHP may not write to the app folder.';
        }
        foreach (['', '/src', '/templates', '/vendor', '/assets', '/bin', '/index.php', '/.htaccess'] as $p) {
            $path = $this->appDir . $p;
            if (is_link($path) && $p !== '') {
                return 'The app folder contains a symbolic link (' . ltrim($p, '/') . ').';
            }
            if (file_exists($path) && !is_writable($path)) {
                return 'PHP may not write to the app folder' . ($p === '' ? '' : ' (' . ltrim($p, '/') . ')') . '.';
            }
        }
        $free = function_exists('disk_free_space') ? @disk_free_space($this->appDir) : false;
        if ($free !== false && $free < self::NEEDED_SPACE) {
            return 'Not enough free disk space (' . intdiv(self::NEEDED_SPACE, 1_000_000) . ' MB needed).';
        }
        return null;
    }

    /**
     * Installs a release. Throws UserError when nothing was changed or the old version is back.
     * @param array $release see UpdateCheck::parse
     * @return bool true = the new version answered; false = installed, but this server cannot call itself to ask
     */
    public function install(array $release): bool
    {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new UserError($problem);
        }
        if (!version_compare($release['version'], McpServer::VERSION, '>')) {
            throw new UserError('Version ' . $release['version'] . ' is not newer than the installed one.');
        }
        $this->cfg->ensureDataDir();
        $mutex = fopen($this->cfg->dataDir . '/.updating', 'c');
        if ($mutex === false || !flock($mutex, LOCK_EX | LOCK_NB)) {
            throw new UserError('Another update is running.');
        }
        ignore_user_abort(true);
        @set_time_limit(600);
        try {
            UpdateSwap::mkdir($this->dir);
            $zip = $this->dir . '/release.zip';
            $this->download($release, $zip);
            $entries = $this->unpack($zip, $release['version']);
            $this->checkRelease($entries);
            $this->keepPhpHandler();
            return $this->replace($entries, $release['version']);
        } catch (UserError $e) {
            throw $e;
        } catch (Throwable $e) {
            error_log('any-mail-mcp: update: ' . $e->getMessage());
            throw new UserError($e->getMessage());
        } finally {
            foreach (['release.zip', 'new', 'failed', 'token', 'copy.tmp', 'plan.tmp'] as $f) {
                UpdateSwap::delete($this->dir . '/' . $f);
            }
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    private function download(array $release, string $file): void
    {
        $asset = $release['asset'] ?? null;
        if (!is_array($asset)) {
            throw new UserError('GitHub gives no checksum for this release, so the download cannot be checked.');
        }
        $in = @fopen(UpdateCheck::DOWNLOAD . 'v' . $release['version'] . '/' . UpdateCheck::ASSET, 'rb', false, stream_context_create([
            'http' => ['timeout' => 30, 'header' => "User-Agent: any-mail-mcp-php\r\n"]]));
        if ($in === false) {
            throw new UserError('The download from GitHub failed. Please try again later.');
        }
        $out = fopen($file, 'wb');
        if ($out === false) {
            throw new UserError('Cannot write to ' . $this->dir);
        }
        $n = stream_copy_to_stream($in, $out, self::MAX_ZIP + 1);
        fclose($in);
        if (!fclose($out) || $n === false || $n > self::MAX_ZIP || $n !== $asset['size'] || !hash_equals($asset['sha256'], (string) hash_file('sha256', $file))) {
            throw new UserError('The download is incomplete or not the file GitHub lists for this release (checksum differs).');
        }
    }

    /** @return list<string> top-level files and folders of the release, now in .update/new */
    private function unpack(string $file, string $version): array
    {
        $new = $this->dir . '/new';
        UpdateSwap::delete($new);
        UpdateSwap::mkdir($new);
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new UserError('The downloaded file is not a ZIP archive.');
        }
        try {
            if ($zip->numFiles > self::MAX_FILES) {
                throw new UserError('Unexpected release: too many files.');
            }
            // Look at everything before writing anything.
            $files = $entries = [];
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $s = $zip->statIndex($i);
                $path = $s === false ? null : self::safePath((string) $s['name']);
                $unix = $zip->getExternalAttributesIndex($i, $os, $attr) && $os === ZipArchive::OPSYS_UNIX ? ($attr >> 16) & 0170000 : 0;
                if ($path === null || !in_array($unix, [0, 0100000, 0040000], true)) {
                    throw new UserError('Unexpected release: the archive contains an unsafe path.');
                }
                if ($path === '' || str_ends_with((string) $s['name'], '/')) {
                    continue;
                }
                $size += (int) $s['size'];
                $files[$i] = [$path, (int) $s['size']];
                $entries[explode('/', $path)[0]] = true;
            }
            if ($size > self::MAX_UNPACKED) {
                throw new UserError('Unexpected release: too large.');
            }
            foreach ($files as $i => [$path, $bytes]) {
                UpdateSwap::mkdir(dirname($new . '/' . $path));
                $in = $zip->getStreamIndex($i);
                $out = fopen($new . '/' . $path, 'xb');
                if ($in === false || $out === false || stream_copy_to_stream($in, $out, $bytes + 1) !== $bytes || !fclose($out)) {
                    throw new UserError('The release could not be unpacked (disk full?).');
                }
                fclose($in);
            }
        } finally {
            $zip->close();
        }
        foreach (self::REQUIRED as $f) {
            if (!is_file($new . '/' . $f)) {
                throw new UserError('Unexpected release: ' . $f . ' is missing.');
            }
        }
        if (!str_contains((string) file_get_contents($new . '/src/McpServer.php'), "VERSION = '" . $version . "'")) {
            throw new UserError('Unexpected release: the archive holds another version.');
        }
        return array_map('strval', array_keys($entries));
    }

    /** Path below the app folder; '' for the root folder itself; null when it must not be written. */
    public static function safePath(string $name): ?string
    {
        if (!str_starts_with($name, self::ROOT) || preg_match('~[\x00-\x1f\x7f\\\\:]~', $name)) {
            return null;
        }
        $path = rtrim(substr($name, strlen(self::ROOT)), '/');
        if ($path === '') {
            return '';
        }
        $parts = explode('/', $path);
        if (array_intersect($parts, ['', '.', '..']) !== [] || $parts[0] === 'data' || str_starts_with(strtolower($parts[0]), '.update')) {
            return null; // data/ may hold the settings, .update is ours
        }
        return $path;
    }

    /** Does the release run here? Requirements from its composer.json, and every file of ours must compile on this PHP. */
    private function checkRelease(array $entries): void
    {
        $new = $this->dir . '/new';
        $data = realpath($this->cfg->dataDir) . '/';
        foreach ($entries as $e) {
            if (str_starts_with($data, realpath($this->appDir) . '/' . $e . '/')) {
                throw new UserError('The data folder is inside "' . $e . '", which an update replaces. Move it first.');
            }
        }
        $require = json_decode((string) file_get_contents($new . '/composer.json'), true)['require'] ?? [];
        if (!preg_match('/^>=\s*(\d+(?:\.\d+)*)$/', (string) ($require['php'] ?? ''), $m)) {
            throw new UserError('Unexpected release: it does not say which PHP version it needs.');
        }
        if (version_compare(PHP_VERSION, $m[1], '<')) {
            throw new UserError('The new version needs PHP ' . $m[1] . ' or newer; this server runs ' . PHP_VERSION . '. Switch PHP in your hosting panel first.');
        }
        foreach (array_keys($require) as $r) {
            if (str_starts_with((string) $r, 'ext-') && !extension_loaded(substr((string) $r, 4))) {
                throw new UserError('The new version needs the PHP extension "' . substr((string) $r, 4) . '". Switch it on in your hosting panel first.');
            }
        }
        if (!function_exists('token_get_all')) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($new, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $path = substr((string) $f, strlen($new) + 1);
            if (str_ends_with($path, '.php') && !str_starts_with($path, 'vendor/')) {
                try {
                    token_get_all((string) file_get_contents((string) $f), TOKEN_PARSE);
                } catch (ParseError $e) {
                    throw new UserError('The new version does not run on this PHP (' . $path . ': ' . $e->getMessage() . ').');
                }
            }
        }
    }

    /** cPanel writes the chosen PHP version into .htaccess; without those lines the site could fall back to an old PHP. */
    private function keepPhpHandler(): void
    {
        $now = (string) @file_get_contents($this->appDir . '/.htaccess');
        $file = $this->dir . '/new/.htaccess';
        if (preg_match('/^# php -- BEGIN cPanel-generated handler.*?^# php -- END cPanel-generated handler[^\n]*$/ms', $now, $m)
            && file_put_contents($file, "\n" . $m[0] . "\n", FILE_APPEND) === false) {
            throw new UserError('Cannot write to ' . $this->dir);
        }
        // Same permissions as the installed files: some hosts refuse to run group-writable ones.
        $fileMode = (int) fileperms($this->appDir . '/index.php') & 0777;
        $dirMode = (int) fileperms($this->appDir . '/src') & 0777;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . '/new', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            @chmod((string) $f, $f->isDir() ? $dirMode : $fileMode);
        }
    }

    private function replace(array $entries, string $version): bool
    {
        // From the swap on, a class loaded for the first time would come from the new version.
        foreach ([UpdateSwap::class, ActivityLog::class, FileStore::class, Crypto::class, KeyMissing::class, UserError::class, Http::class] as $c) {
            class_exists($c);
        }
        $token = bin2hex(random_bytes(24));
        if (file_put_contents($this->dir . '/token', $token) === false) {
            throw new UserError('Cannot write to ' . $this->dir);
        }
        @chmod($this->dir . '/token', 0600);
        // Many hosts do not let a site call itself. Only if it works now does a failure afterwards mean anything.
        $canAsk = $this->runningVersion($token) === McpServer::VERSION;

        for ($until = microtime(true) + self::WAIT_FOR_REQUESTS; !flock($this->requestLock, LOCK_EX | LOCK_NB); usleep(100_000)) {
            if (microtime(true) > $until) {
                flock($this->requestLock, LOCK_SH);
                throw new UserError('The site is busy right now. Please try again in a minute.');
            }
        }
        try {
            UpdateSwap::apply($this->appDir, $entries);
            if ($canAsk) {
                $answer = null;
                for ($i = 0; $i < 5 && $answer !== $version; $i++) { // PHP may notice changed files only after seconds
                    usleep($i === 0 ? 0 : 1_500_000);
                    $answer = $this->runningVersion($token);
                }
                if ($answer !== $version) {
                    throw new UserError('The new version did not start on this server.');
                }
            }
            UpdateSwap::finish($this->appDir);
            return $canAsk;
        } catch (Throwable $e) {
            error_log('any-mail-mcp: update failed: ' . $e->getMessage());
            if (is_file($this->dir . '/plan.json')) {
                UpdateSwap::rollback($this->appDir);
            }
            throw new UserError(rtrim($e->getMessage(), '.') . '. The previous version was restored; nothing else changed.');
        } finally {
            flock($this->requestLock, LOCK_SH);
        }
    }

    /** Version the site answers with (see App::updateCheck), or null when it cannot be asked. */
    private function runningVersion(string $token): ?string
    {
        $body = @file_get_contents($this->base . '/index.php', false, stream_context_create(['http' => [
            'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "X-Amm-Update: $token\r\n"]]), 0, 10_000);
        $r = json_decode((string) $body, true);
        return is_array($r) && ($r['ok'] ?? false) === true && is_string($r['version'] ?? null) ? $r['version'] : null;
    }
}
