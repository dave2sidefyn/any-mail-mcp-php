<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Crypto;
use AnyMailMcp\FileStore;
use AnyMailMcp\UserError;

/**
 * Files for attachments that are too large to pass inline as base64.
 *
 * create_upload_url gives an attachment_id and a secret upload URL; the file is sent there with one PUT (or POST)
 * request, and the attachment_id then works in "attachments" of the compose tools. An upload URL works once and for
 * an hour; the file is kept for a day and only the person who asked for the URL can attach it. Files are stored
 * encrypted in <data>/uploads/ (see Crypto::seal).
 */
final class Uploads
{
    public const MAX_BYTES = Mime::MAX_ATTACHMENT_BYTES;
    public const URL_SECONDS = 3600;
    public const KEEP_SECONDS = 86400;
    private const MAX_OPEN = 50;

    private readonly string $dir;
    private readonly FileStore $store;

    public function __construct(string $dataDir, private readonly Crypto $crypto)
    {
        $this->dir = $dataDir . '/uploads';
        $this->store = new FileStore($this->dir . '/index.php', $crypto);
    }

    /**
     * @param ?string $user the person asking (null = CLI, tests)
     * @return array{id: string, token: string, expires: int}
     */
    public function create(?string $user, string $account, ?string $filename, ?string $mime): array
    {
        $id = 'up_' . bin2hex(random_bytes(12));
        $token = bin2hex(random_bytes(24));
        $this->store->transaction(function (array &$d) use ($id, $token, $user, $account, $filename, $mime): void {
            $this->prune($d);
            $mine = array_filter($d, fn ($u) => ($u['user'] ?? null) === $user);
            if (count($mine) >= self::MAX_OPEN) {
                throw new UserError('Too many open uploads (max ' . self::MAX_OPEN . ' per day); attach or let the older ones expire first');
            }
            $d[$id] = ['user' => $user, 'account' => $account, 'token' => hash('sha256', $token), 'created' => time(),
                'filename' => $filename, 'mime' => $mime, 'size' => null, 'uploaded' => null];
        });
        return ['id' => $id, 'token' => $token, 'expires' => time() + self::URL_SECONDS];
    }

    /**
     * Stores the body of an upload request. Reads at most MAX_BYTES + 1 bytes from $in.
     * @param resource $in
     * @return array{attachment_id: string, size_bytes: int}
     */
    public function receive(string $id, string $token, $in, ?string $contentType): array
    {
        if (!preg_match('/^up_[0-9a-f]{24}$/', $id)) {
            throw new UserError('Unknown upload');
        }
        $meta = $this->store->transaction(function (array &$d) use ($id, $token): array {
            $this->prune($d);
            $u = $d[$id] ?? null;
            if ($u === null || !hash_equals((string) $u['token'], hash('sha256', $token))) {
                throw new UserError('Unknown or expired upload URL');
            }
            if ($u['uploaded'] !== null) {
                throw new UserError('This upload URL was used already; ask for a new one');
            }
            if ($u['created'] + self::URL_SECONDS < time()) {
                throw new UserError('This upload URL has expired; ask for a new one');
            }
            $d[$id]['uploaded'] = -1; // taken: a second request at the same time is refused
            return $u;
        });
        try {
            $data = stream_get_contents($in, self::MAX_BYTES + 1);
            if (!is_string($data) || $data === '') {
                throw new UserError('The upload was empty');
            }
            if (strlen($data) > self::MAX_BYTES) {
                throw new UserError(sprintf('The file is larger than %d MB', self::MAX_BYTES / 1e6));
            }
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
                throw new \RuntimeException('Upload folder unavailable');
            }
            $file = $this->dir . '/' . $id . '.bin';
            if (file_put_contents($file, $this->crypto->seal($data), LOCK_EX) === false) {
                throw new \RuntimeException('Upload cannot be stored');
            }
            @chmod($file, 0600);
        } catch (\Throwable $e) {
            $this->store->transaction(function (array &$d) use ($id): void {
                if (isset($d[$id])) {
                    $d[$id]['uploaded'] = null; // the URL can be tried again
                }
            });
            throw $e;
        }
        $type = $contentType !== null && preg_match('~^([a-z0-9.+-]+/[a-z0-9.+-]+)~i', $contentType, $m)
            && !in_array(strtolower($m[1]), ['application/octet-stream', 'application/x-www-form-urlencoded', 'multipart/form-data'], true)
            ? strtolower($m[1]) : null;
        $size = strlen($data);
        $this->store->transaction(function (array &$d) use ($id, $size, $type): void {
            $d[$id]['uploaded'] = time();
            $d[$id]['size'] = $size;
            $d[$id]['mime'] ??= $type;
        });
        return ['attachment_id' => $id, 'size_bytes' => $size, 'filename' => $meta['filename']];
    }

    /**
     * The file of an upload for an attachment. It stays until it expires, so a draft can be saved and changed again.
     * @return array{name: ?string, mime: ?string, data: string}
     */
    public function get(string $id, ?string $user): array
    {
        $u = $this->store->transaction(function (array &$d) use ($id): ?array {
            $this->prune($d);
            return $d[$id] ?? null;
        });
        if ($u === null || ($u['user'] ?? null) !== $user) {
            throw new UserError('Unknown or expired attachment_id ' . $id . ' (uploads are kept for 24 hours)');
        }
        if (!is_int($u['uploaded']) || $u['uploaded'] <= 0) {
            throw new UserError('Nothing was uploaded for ' . $id . ' yet: send the file to upload_url with PUT first');
        }
        $data = $this->crypto->unseal((string) file_get_contents($this->dir . '/' . $id . '.bin'));
        return ['name' => $u['filename'], 'mime' => $u['mime'], 'data' => $data];
    }

    /** Removes expired uploads and their files. */
    private function prune(array &$d): void
    {
        foreach ($d as $id => $u) {
            if (!is_array($u) || (int) ($u['created'] ?? 0) + self::KEEP_SECONDS < time()) {
                unset($d[$id]);
                @unlink($this->dir . '/' . $id . '.bin');
            }
        }
    }
}
