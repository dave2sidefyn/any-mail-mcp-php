<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\NetGuard;
use AnyMailMcp\UserError;

/**
 * Downloads a file for an attachment from an https URL (attachments: {url}).
 *
 * Only public addresses: the AI must not reach the server's own network (SSRF). Every redirect is checked again and
 * the connection is pinned to the address that was checked (curl CURLOPT_RESOLVE), so DNS cannot change in between.
 */
final class UrlFetch
{
    private const MAX_REDIRECTS = 5;

    /** @param bool $allowLocal tests only: also http and private addresses */
    public function __construct(private readonly bool $allowLocal = false)
    {
    }

    /** @return array{name: ?string, mime: ?string, data: string} */
    public function get(string $url, int $maxBytes): array
    {
        if (!function_exists('curl_init')) {
            throw new UserError('Attachments from a URL need the PHP curl extension on this server; upload the file with create_upload_url instead');
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
            if (!in_array($scheme, $this->allowLocal ? ['https', 'http'] : ['https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
                throw new UserError('Attachment URLs must start with https:// (no user name or password in the URL): ' . self::short($url));
            }
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            $ips = NetGuard::resolve($host);
            if ($ips === []) {
                throw new UserError('Cannot find ' . $host . ' (DNS)');
            }
            if (!$this->allowLocal && ($problem = NetGuard::hostProblem($host)) !== null) {
                throw new UserError('Attachment URL not allowed: ' . str_replace('only public mail servers can be used', 'only public web servers can be used', $problem));
            }
            $ip = $ips[0];
            [$status, $headers, $body] = $this->request($url, $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip), $maxBytes);
            if (in_array($status, [301, 302, 303, 307, 308], true) && isset($headers['location'])) {
                $url = self::absolute($url, $headers['location']);
                continue;
            }
            if ($status !== 200) {
                throw new UserError('Download of ' . self::short($url) . ' failed (HTTP ' . $status . ')');
            }
            $name = null;
            if (isset($headers['content-disposition']) && preg_match('/filename\*\s*=\s*(?:UTF-8|utf-8)\'\'([^;]+)|filename\s*=\s*"?([^";]+)"?/', $headers['content-disposition'], $m)) {
                $name = ($m[1] ?? '') !== '' ? rawurldecode($m[1]) : trim($m[2]);
            }
            if ($name === null || $name === '') {
                $path = rawurldecode((string) ($parts['path'] ?? ''));
                $name = basename($path) !== '' && str_contains(basename($path), '.') ? basename($path) : null;
            }
            $mime = isset($headers['content-type']) && preg_match('~^([a-z0-9.+-]+/[a-z0-9.+-]+)~i', $headers['content-type'], $m)
                && strtolower($m[1]) !== 'application/octet-stream' ? strtolower($m[1]) : null;
            return ['name' => $name, 'mime' => $mime, 'data' => $body];
        }
        throw new UserError('Too many redirects for ' . self::short($url));
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function request(string $url, string $pin, int $maxBytes): array
    {
        $body = '';
        $headers = [];
        $tooLarge = false;
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RESOLVE => [$pin], CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => 'any-mail-mcp-php attachment',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$headers): int {
                if (preg_match('~^HTTP/~', $line)) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0; // stops the transfer
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $error = curl_error($c);
        if ($tooLarge) {
            throw new UserError(sprintf('The file at %s is larger than %d MB', self::short($url), $maxBytes / 1e6));
        }
        if ($ok === false && $status === 0) {
            throw new UserError('Download of ' . self::short($url) . ' failed: ' . mb_substr($error, 0, 160));
        }
        return [$status, $headers, $body];
    }

    private static function absolute(string $base, string $location): string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return $p['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $root . $location;
        }
        return $root . rtrim(dirname((string) ($p['path'] ?? '/')), '/') . '/' . $location;
    }

    private static function short(string $url): string
    {
        return mb_substr((string) preg_replace('/\?.*$/', '', $url), 0, 120);
    }
}
