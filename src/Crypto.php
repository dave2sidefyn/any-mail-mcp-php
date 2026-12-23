<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Encrypts the configuration, mail passwords and the stores with personal data (see FileStore) with libsodium
 * (XSalsa20-Poly1305). The key lives in its own file (data/secret.key.php), so a leaked config.php,
 * data file or backup of them alone reveals nothing. Values look like "enc:v1:<base64>". Without ext-sodium values stay plain text.
 *
 * The key is created once, with the first encrypted value. It is never replaced by a new one while an encrypted
 * configuration exists: then only the recovery key (the same key, written for people) brings the installation back.
 */
final class Crypto
{
    public const PREFIX = 'enc:v1:';
    private const KEY_FILE = '/secret.key.php';
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** @var array<string, string> key per data folder, read once per request */
    private static array $keys = [];

    public function __construct(private readonly string $dataDir)
    {
    }

    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox');
    }

    public function encrypt(string $plain): string
    {
        if ($plain === '' || !self::available()) {
            return $plain;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function decrypt(string $value): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        if (!self::available()) {
            throw new RuntimeException('Stored password is encrypted but ext-sodium is missing');
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Stored password is damaged');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if ($plain === false) {
            throw new RuntimeException('Stored password cannot be decrypted (secret.key.php changed?)');
        }
        return $plain;
    }

    /** Binary encryption for larger data (uploaded attachments): nonce + ciphertext, no base64. Without ext-sodium the data stays as is. */
    public function seal(string $data): string
    {
        if (!self::available()) {
            return "plain\n" . $data;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return "seal1\n" . $nonce . sodium_crypto_secretbox($data, $nonce, $this->key());
    }

    public function unseal(string $sealed): string
    {
        $kind = substr($sealed, 0, 6);
        if ($kind === "plain\n") {
            return substr($sealed, 6);
        }
        if ($kind !== "seal1\n" || !self::available()) {
            throw new RuntimeException('Stored file cannot be read');
        }
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = sodium_crypto_secretbox_open(substr($sealed, 6 + $n), substr($sealed, 6, $n), $this->key());
        if ($plain === false) {
            throw new RuntimeException('Stored file is damaged');
        }
        return $plain;
    }

    /**
     * The key written for people: 52 letters and digits in groups of four. Case, spaces and dashes do not matter
     * when it is typed back in.
     */
    public function recoveryKey(): string
    {
        $bits = '';
        foreach (str_split($this->key()) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split(str_pad($bits, (int) ceil(strlen($bits) / 5) * 5, '0'), 5) as $chunk) {
            $out .= self::BASE32[bindec($chunk)];
        }
        return implode('-', str_split($out, 4));
    }

    /** The key in a typed-in recovery key, or null when it cannot be one. */
    public static function keyFromRecovery(string $text): ?string
    {
        $chars = strtr(strtoupper((string) preg_replace('/[\s\-]/', '', $text)), ['0' => 'O', '1' => 'I', '8' => 'B']);
        if (strlen($chars) !== 52 || strspn($chars, self::BASE32) !== 52) {
            return null;
        }
        $bits = '';
        foreach (str_split($chars) as $c) {
            $bits .= str_pad(decbin(strpos(self::BASE32, $c)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split(substr($bits, 0, 256), 8) as $byte) {
            $key .= chr(bindec($byte));
        }
        return $key;
    }

    /** Puts a key (from keyFromRecovery) in place, e.g. after the key file was lost. */
    public function restore(string $key): void
    {
        self::writeKey($this->dataDir . self::KEY_FILE, $key);
        self::$keys[$this->dataDir . self::KEY_FILE] = $key;
    }

    private function key(): string
    {
        $file = $this->dataDir . self::KEY_FILE;
        if (isset(self::$keys[$file])) {
            return self::$keys[$file];
        }
        if (is_file($file)) {
            $hex = (static fn (string $f) => require $f)($file);
            $key = is_string($hex) ? hex2bin($hex) : false;
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new KeyMissing('secret.key.php is invalid');
            }
        } elseif (Config::isEncrypted($this->dataDir)) {
            // A new key would open nothing and lock the old data away for good.
            throw new KeyMissing('secret.key.php is missing');
        } else {
            $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            self::writeKey($file, $key);
        }
        return self::$keys[$file] = $key;
    }

    private static function writeKey(string $file, string $key): void
    {
        Config::atomicWrite($file, "<?php\n// Encryption key for the configuration, mail passwords and logs. Keep it secret and back it up\n"
            . "// separately: without it nothing here can be read. Admins can show it as recovery key in the admin area.\nreturn '" . bin2hex($key) . "';\n");
    }
}
