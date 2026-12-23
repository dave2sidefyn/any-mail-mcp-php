<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\Uploads;
use AnyMailMcp\Mail\UrlFetch;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

/** The upload URL of create_upload_url over HTTP, and attachments downloaded from a URL. Needs no mail server. */
final class UploadHttpTest extends TestCase
{
    private static string $dir;
    private static LocalServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$dir = TestEnv::dataDir();
        TestEnv::install(self::$dir);
        self::$server = new LocalServer(self::$dir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
        TestEnv::rmrf(self::$dir);
        putenv('ANY_MAIL_MCP_DATA');
    }

    public function testPutToUploadUrl(): void
    {
        $uploads = new Uploads(self::$dir, new Crypto(self::$dir));
        $u = $uploads->create('u1', 'alice@example.test', null, null);
        $data = random_bytes(200_000);
        [$st, , $body] = self::$server->request('PUT', '/upload/' . $u['id'] . '?t=' . $u['token'], $data, ['Content-Type: image/png']);
        $this->assertSame(200, $st, $body);
        $this->assertSame(200_000, json_decode($body, true)['size_bytes']);
        $this->assertSame(['name' => null, 'mime' => 'image/png', 'data' => $data], $uploads->get($u['id'], 'u1'));

        [$st, , $body] = self::$server->request('PUT', '/upload/' . $u['id'] . '?t=' . $u['token'], 'again', ['Content-Type: text/plain']);
        $this->assertSame(400, $st, 'an upload URL works once');
        $u2 = $uploads->create('u1', 'alice@example.test', 'a.txt', null);
        [$st] = self::$server->request('PUT', '/upload/' . $u2['id'] . '?t=' . str_repeat('0', 48), 'x', ['Content-Type: text/plain']);
        $this->assertSame(400, $st, 'wrong token');
        [$st] = self::$server->request('GET', '/upload/' . $u2['id'] . '?t=' . $u2['token']);
        $this->assertSame(405, $st);
    }

    public function testUrlAttachmentsArePublicHttpsOnly(): void
    {
        foreach (['http://example.com/a.pdf' => 'https://', 'https://127.0.0.1/a.pdf' => 'not allowed', 'https://user:pw@example.com/a' => 'https://',
                     'file:///etc/passwd' => 'https://'] as $url => $why) {
            try {
                (new UrlFetch())->get($url, 1000);
                $this->fail($url . ' accepted');
            } catch (UserError $e) {
                $this->assertStringContainsString($why, $e->getMessage(), $url);
            }
        }
        // The download itself (tests may use the local server): follows redirects, keeps to the size limit.
        $f = (new UrlFetch(true))->get(self::$server->base . '/', 2_000_000);
        $this->assertStringContainsString('<html', $f['data']);
        $this->assertSame('text/html', $f['mime']);
        $this->expectExceptionMessage('larger than');
        (new UrlFetch(true))->get(self::$server->base . '/', 100);
    }
}
