<?php
declare(strict_types=1);

namespace AnyMailMcp;

use AnyMailMcp\Mail\Signature;
use Throwable;

/** HTTP front controller: routes OAuth, discovery, signature assets and MCP requests. */
final class App
{
    /** @param resource|null $requestLock held during the request, see Updater */
    public static function run(string $appDir, $requestLock = null): never
    {
        try {
            $cfg = Config::load($appDir);
        } catch (KeyMissing $e) {
            error_log('any-mail-mcp: config: ' . $e->getMessage());
            Recovery::handle(Config::locateDataDir($appDir));
        } catch (Throwable $e) {
            error_log('any-mail-mcp: config: ' . $e->getMessage());
            Http::json(['error' => 'server_misconfigured', 'error_description' => 'Configuration cannot be loaded'], 500);
        }
        Http::securityHeaders($cfg);
        if (defined('AMM_UPDATE_CHECK')) {
            self::updateCheck($cfg);
        }
        $route = Http::route();
        $base = Http::baseUrl($cfg);
        $oauth = OAuth::forConfig($cfg);
        $users = new Users($cfg);
        $users->migrateLegacy();
        $users->migrateOwners();

        if (str_starts_with($route, '/signature-assets/')) {
            self::asset($cfg, substr($route, strlen('/signature-assets/')));
        }
        if (Http::method() === 'OPTIONS') {
            self::cors();
            http_response_code(204);
            exit;
        }
        if (!Http::isHttps($cfg) && !Http::isLocal()) {
            Http::json(['error' => 'https_required', 'error_description' => 'Serve this app over HTTPS'], 403);
        }

        // RFC 8414 / RFC 9728 discovery, also with the resource path appended (".../mcp").
        if (preg_match('~^/\.well-known/(oauth-authorization-server|openid-configuration)(/.*)?$~', $route)) {
            self::cors();
            Http::json($oauth->authorizationServerMetadata($base));
        }
        if (preg_match('~^/\.well-known/oauth-protected-resource(/.*)?$~', $route)) {
            self::cors();
            Http::json($oauth->protectedResourceMetadata($base));
        }

        if (preg_match('~^/upload/(up_[0-9a-f]{24})$~', $route, $m)) {
            self::upload($cfg, $m[1]);
        }
        if ($route === '/setup' || $route === '/help' || $route === '/invite' || $route === '/admin' || str_starts_with($route, '/admin/')) {
            Admin\Admin::handle($cfg, $oauth, $base, $route, $requestLock);
        }
        match ($route) {
            '/oauth/register' => (function () use ($oauth, $base) { self::cors(); $oauth->register($base); })(),
            '/oauth/authorize' => $oauth->authorize($base),
            '/oauth/token' => (function () use ($oauth, $base) { self::cors(); $oauth->token($base); })(),
            '/', '/mcp' => self::mcp($cfg, $oauth, $base),
            default => Http::json(['error' => 'not_found'], 404),
        };
        exit;
    }

    /** Answers the update (see Updater): settings readable, pages and tools load. Runs before anything is migrated. */
    private static function updateCheck(Config $cfg): never
    {
        try {
            $ok = Page::render('Update', View::render('running', ['base' => ''])) !== ''
                && Tools::create($cfg, new Crypto($cfg->dataDir), '')->list() !== [];
        } catch (Throwable $e) {
            error_log('any-mail-mcp: update check: ' . $e->getMessage());
            $ok = false;
        }
        Http::json(['ok' => $ok, 'version' => McpServer::VERSION], $ok ? 200 : 500);
    }

    private static function mcp(Config $cfg, OAuth $oauth, string $base): never
    {
        self::cors();
        $method = Http::method();
        if ($method === 'GET' && !str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/event-stream')) {
            if (!$cfg->isInstalled()) {
                Http::redirect($base . '/setup');
            }
            Http::html(Page::render('any-mail-mcp is running', View::render('running', ['base' => $base])));
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            Http::json(['error' => 'method_not_allowed'], 405);
        }
        $who = $oauth->authenticate(Http::bearerToken());
        if ($who === null) {
            Http::json(['error' => 'invalid_token', 'error_description' => 'Authorization required'], 401, [$oauth->challengeHeader($base)]);
        }
        $raw = file_get_contents('php://input', false, null, 0, 50_000_000);
        try {
            $payload = json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            Http::json(McpServer::error(null, -32700, 'Parse error'), 400);
        }
        @set_time_limit(120);
        $crypto = new Crypto($cfg->dataDir);
        $user = (new Users($cfg))->get($who['user']);
        $log = new ActivityLog($cfg->dataDir);
        $response = (new McpServer(Tools::create($cfg, $crypto, $base, $user, ['id' => $who['user'], 'name' => $user['name'] ?? null, 'app' => $who['app']]), $log, $who['app'], $who['user'], $user['name'] ?? null))->handle($payload);
        if ($response === null) {
            http_response_code(202);
            exit;
        }
        Http::json($response);
    }

    /** Receives a file for create_upload_url: the raw file as body of a PUT (or POST) request; the secret t in the URL authorizes it. */
    private static function upload(Config $cfg, string $id): never
    {
        self::cors();
        if (!in_array(Http::method(), ['PUT', 'POST'], true)) {
            header('Allow: PUT, POST');
            Http::json(['error' => 'method_not_allowed', 'error_description' => 'Send the file with PUT'], 405);
        }
        if (!(new RateLimit($cfg->dataDir))->hit('upload:' . Http::clientIp($cfg), 60, 3600)) {
            Http::json(['error' => 'rate_limited'], 429);
        }
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > Mail\Uploads::MAX_BYTES) {
            Http::json(['error' => 'too_large', 'error_description' => sprintf('Max %d MB', Mail\Uploads::MAX_BYTES / 1e6)], 413);
        }
        @set_time_limit(300);
        Mail\AttachmentReader::raiseMemory(3 * Mail\Uploads::MAX_BYTES);
        $in = fopen('php://input', 'rb');
        try {
            $r = (new Mail\Uploads($cfg->dataDir, new Crypto($cfg->dataDir)))->receive($id, (string) ($_GET['t'] ?? ''), $in,
                isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : null);
        } catch (UserError $e) {
            Http::json(['error' => 'upload_failed', 'error_description' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            error_log('any-mail-mcp: upload: ' . $e->getMessage());
            Http::json(['error' => 'upload_failed', 'error_description' => 'The file could not be stored'], 500);
        }
        Http::json(['ok' => true] + $r + ['next' => 'Attach it with {"attachment_id": "' . $id . '"} in attachments.']);
    }

    /** Signature logos are public by design (mail clients load them without credentials). */
    private static function asset(Config $cfg, string $file): never
    {
        $sig = new Signature($cfg->dataDir . '/signature-assets', '');
        $path = $sig->assetPath(rawurldecode($file));
        if ($path === null) {
            Http::json(['error' => 'not_found'], 404);
        }
        $type = Mail\Mime::guessMime($path);
        header_remove('Cache-Control');
        header('Content-Type: ' . $type);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Length: ' . filesize($path));
        if ($type === 'image/svg+xml') {
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        }
        readfile($path);
        exit;
    }

    private static function cors(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id');
        header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
    }
}
