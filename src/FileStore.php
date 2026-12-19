<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Small JSON key/value store in one file, guarded by "<?php exit; ?>" so the file reveals nothing
 * when requested over HTTP. Every access is an exclusive, locked read-modify-write transaction.
 *
 * With a Crypto the JSON is stored encrypted (stores that hold personal data: approvals, activity, known recipients).
 * Files written before that are still read and come back encrypted on their next write.
 */
final class FileStore
{
    private const GUARD = "<?php exit; ?>\n";

    public function __construct(private readonly string $file, private readonly ?Crypto $crypto = null)
    {
    }

    /**
     * @template T
     * @param callable(array &$data): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Storage directory unavailable');
        }
        $h = fopen($this->file, 'c+');
        if ($h === false) {
            throw new RuntimeException('Storage unavailable');
        }
        @chmod($this->file, 0600);
        try {
            if (!flock($h, LOCK_EX)) {
                throw new RuntimeException('Storage lock failed');
            }
            $raw = stream_get_contents($h);
            if (str_starts_with((string) $raw, self::GUARD)) {
                $raw = substr($raw, strlen(self::GUARD));
            }
            $raw = trim((string) $raw);
            if ($this->crypto !== null && str_starts_with($raw, Crypto::PREFIX)) {
                $raw = $this->crypto->decrypt($raw);
            }
            $data = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $result = $fn($data);
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $out = self::GUARD . ($this->crypto !== null ? $this->crypto->encrypt($json) : $json);
            rewind($h);
            if (!ftruncate($h, 0) || fwrite($h, $out) !== strlen($out) || !fflush($h)) {
                throw new RuntimeException('Storage write failed');
            }
            return $result;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
