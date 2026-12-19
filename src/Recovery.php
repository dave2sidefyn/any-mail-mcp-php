<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Shown instead of the whole site while the configuration cannot be decrypted: secret.key.php is missing or wrong
 * (e.g. a backup restored without it). Typing the recovery key puts the key back. A new key is never made here –
 * it would open nothing. No sign-in is possible (people are in the configuration), and none is needed: only the
 * right key gets past this page, and it only restores what was there.
 */
final class Recovery
{
    public static function handle(string $dataDir): never
    {
        Http::securityHeaders();
        $route = Http::route();
        $browser = Http::method() === 'POST' ? $route === '/recover'
            : !str_starts_with($route, '/oauth/') && !str_starts_with($route, '/.well-known/') && $route !== '/mcp';
        if (!$browser) {
            Http::json(['error' => 'temporarily_unavailable',
                'error_description' => 'This installation is locked: its encryption key is missing. An admin restores it with the recovery key.'], 503);
        }
        $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'; // the proxy setting is in the locked configuration
        if (!$https && !Http::isLocal()) {
            Http::json(['error' => 'https_required', 'error_description' => 'Serve this app over HTTPS'], 403);
        }
        $error = null;
        if (Http::method() === 'POST') {
            $key = Crypto::keyFromRecovery((string) ($_POST['recovery_key'] ?? ''));
            if ($key === null) {
                $error = 'That is not a recovery key: it has 52 letters and digits, usually in groups of four.';
            } elseif (!self::opens($dataDir, $key)) {
                $error = 'This recovery key does not open this installation. Check for typing errors, or try the key of another installation.';
            } else {
                (new Crypto($dataDir))->restore($key);
                error_log('any-mail-mcp: encryption key restored from the recovery key');
                Http::html(Page::render('Installation restored', View::render('recovery', ['done' => true, 'error' => null,
                    'login' => Http::basePath() . '/admin/login'])));
            }
        }
        Http::html(Page::render('Recovery key needed', View::render('recovery', ['done' => false, 'error' => $error,
            'action' => Http::basePath() . '/recover'])), $error === null ? 503 : 400);
    }

    private static function opens(string $dataDir, string $key): bool
    {
        $raw = trim(substr((string) file_get_contents($dataDir . '/config.php'), strlen("<?php exit; ?>\n")));
        $data = base64_decode(substr($raw, strlen(Crypto::PREFIX)), true);
        if (!str_starts_with($raw, Crypto::PREFIX) || $data === false || strlen($data) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return false;
        }
        return sodium_crypto_secretbox_open(substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key) !== false;
    }
}
