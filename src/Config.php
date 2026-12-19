<?php
declare(strict_types=1);

namespace AnyMailMcp;

use RuntimeException;

/**
 * Installation configuration, stored encrypted in data/config.php (behind "<?php exit; ?>", so the file prints nothing
 * even if a misconfigured web server executes it). Without ext-sodium, and in installations from before
 * v1.1.0 until their next save, it is a PHP file that returns an array.
 *
 * Shape:
 *   users                array         people and their mailboxes, see Users
 *   admin_password_hash  string|null   only in installations from before Users; migrated on first request
 *   public_url           string|null   override for the base URL (default: detected per request)
 *   trust_proxy          bool          honour X-Forwarded-Proto / -Host from a reverse proxy
 *   oauth_redirect_hosts string[]      hosts that OAuth clients may redirect to
 *   api_tokens           array         [sha256(token) => ['name' => ..., 'created' => ts, 'user' => id]]
 *   accounts             array         [email => account], see Account::normalize()
 */
final class Config
{
    public const DEFAULT_REDIRECT_HOSTS = ['claude.ai', 'claude.com', 'chatgpt.com', 'localhost', '127.0.0.1'];

    private function __construct(
        public readonly string $appDir,
        public readonly string $dataDir,
        private array $data,
    ) {
    }

    private const GUARD = "<?php exit; ?>\n";

    /** @throws KeyMissing when the configuration is encrypted and its key is missing or wrong */
    public static function load(string $appDir): self
    {
        $dataDir = self::locateDataDir($appDir);
        return new self($appDir, $dataDir, self::read($dataDir));
    }

    /** The settings stored in a data folder (decrypted). */
    public static function read(string $dataDir): array
    {
        $file = $dataDir . '/config.php';
        if (!is_file($file)) {
            return [];
        }
        if (self::isEncrypted($dataDir)) {
            $raw = trim(substr((string) file_get_contents($file), strlen(self::GUARD)));
            try {
                $json = (new Crypto($dataDir))->decrypt($raw);
            } catch (KeyMissing $e) {
                throw $e;
            } catch (RuntimeException) {
                throw new KeyMissing('secret.key.php does not match the configuration');
            }
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } else {
            $data = (static fn (string $f) => require $f)($file);
        }
        if (!is_array($data)) {
            throw new RuntimeException('data/config.php does not hold the settings');
        }
        return $data;
    }

    public static function isEncrypted(string $dataDir): bool
    {
        $h = @fopen($dataDir . '/config.php', 'rb');
        if ($h === false) {
            return false;
        }
        $start = (string) fread($h, strlen(self::GUARD));
        fclose($h);
        return $start === self::GUARD;
    }

    /**
     * Data lives outside the web root when possible: ANY_MAIL_MCP_DATA env var, then a sibling
     * folder "<app>-data" next to the app folder, then "data/" inside the app (protected by .htaccess
     * and by PHP guards in every file written there).
     */
    public static function locateDataDir(string $appDir): string
    {
        $env = getenv('ANY_MAIL_MCP_DATA');
        if (is_string($env) && $env !== '') {
            return rtrim($env, '/');
        }
        $sibling = self::siblingDir($appDir);
        if (is_dir($sibling)) {
            return $sibling;
        }
        $inside = $appDir . '/data';
        return self::moveOutOfWebRoot($inside, $sibling) ? $sibling : $inside;
    }

    private static function siblingDir(string $appDir): string
    {
        return dirname($appDir) . '/' . basename($appDir) . '-data';
    }

    /**
     * Moves data/ out of the web root without the admin doing anything: only when the folder next to the app
     * is outside the web root and may be created. A fresh install starts there; an existing data/ folder is moved
     * once (a rename, so the files keep their permissions). Not on the built-in development server.
     */
    private static function moveOutOfWebRoot(string $inside, string $sibling): bool
    {
        if (PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli' || !self::outsideWebRoot($sibling) || !@is_writable(dirname($sibling))) {
            return false;
        }
        $lock = @fopen(dirname($sibling) . '/.' . basename($sibling) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            if (is_dir($sibling)) {
                return true; // another request just did it
            }
            $ok = is_dir($inside) ? @rename($inside, $sibling) : @mkdir($sibling, 0700);
            if ($ok) {
                @chmod($sibling, 0700);
                error_log('any-mail-mcp: data folder is now ' . $sibling . ' (outside the web root)');
            }
            return $ok;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink(dirname($sibling) . '/.' . basename($sibling) . '.lock');
        }
    }

    private static function outsideWebRoot(string $dir): bool
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($root === false || $root === '') {
            return false; // unknown web root: don't guess
        }
        $parent = realpath(dirname($dir));
        return $parent !== false && !str_starts_with($parent . '/' . basename($dir) . '/', rtrim($root, '/') . '/');
    }

    /** True when the data folder is reachable below the web root (then admins see a hint). */
    public function dataInWebRoot(): bool
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $data = realpath($this->dataDir);
        return PHP_SAPI !== 'cli-server' && $root !== false && $root !== '' && $data !== false && str_starts_with($data . '/', rtrim($root, '/') . '/');
    }

    public function ensureDataDir(): void
    {
        if (!is_dir($this->dataDir) && !@mkdir($this->dataDir, 0700, true) && !is_dir($this->dataDir)) {
            throw new RuntimeException('Cannot create data directory ' . $this->dataDir);
        }
        $ht = $this->dataDir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\nDeny from all\n");
        }
        $idx = $this->dataDir . '/index.html';
        if (!is_file($idx)) {
            @file_put_contents($idx, '');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function all(): array
    {
        return $this->data;
    }

    public function isInstalled(): bool
    {
        return ($this->data['users'] ?? []) !== []
            || (is_string($this->data['admin_password_hash'] ?? null) && $this->data['admin_password_hash'] !== '');
    }

    /** @return array<string, array> accounts keyed by lower-case e-mail */
    public function accounts(): array
    {
        $out = [];
        foreach ((array) ($this->data['accounts'] ?? []) as $key => $acc) {
            if (is_array($acc)) {
                $out[strtolower((string) $key)] = Account::normalize($acc + ['email' => (string) $key]);
            }
        }
        return $out;
    }

    public function account(string $email): array
    {
        $acc = $this->accounts()[strtolower(trim($email))] ?? null;
        if ($acc === null) {
            throw new UserError('Unknown account "' . $email . '". Use list_accounts to see the configured accounts.');
        }
        return $acc;
    }

    public function redirectHosts(): array
    {
        $hosts = $this->data['oauth_redirect_hosts'] ?? self::DEFAULT_REDIRECT_HOSTS;
        return array_values(array_filter(array_map('strtolower', (array) $hosts), 'is_string'));
    }

    public function save(): void
    {
        $this->ensureDataDir();
        $php = Crypto::available()
            ? self::GUARD . (new Crypto($this->dataDir))->encrypt(json_encode($this->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n"
            : "<?php\n// any-mail-mcp-php configuration. Managed by setup/admin; edit with care.\nreturn " . var_export($this->data, true) . ";\n";
        self::atomicWrite($this->dataDir . '/config.php', $php);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->dataDir . '/config.php', true);
        }
    }

    public static function atomicWrite(string $file, string $contents): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $contents, LOCK_EX) !== strlen($contents)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot write ' . basename($file));
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Cannot replace ' . basename($file));
        }
    }
}
