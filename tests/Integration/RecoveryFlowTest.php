<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * An admin shows the recovery key after typing the password again. When secret.key.php is lost, the site shows
 * only the recovery page; the right recovery key brings everything back, a wrong one changes nothing.
 */
final class RecoveryFlowTest extends TestCase
{
    private LocalServer $server;
    private string $dataDir;

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        TestEnv::install($this->dataDir);
        $this->server = new LocalServer($this->dataDir);
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop();
            TestEnv::rmrf($this->dataDir);
        }
    }

    private function http(string $method, string $path, ?array $form = null): array
    {
        return $this->server->request($method, $path, $form);
    }

    private static function csrf(string $html): string
    {
        preg_match('~name="csrf" value="([a-f0-9]+)"~', $html, $m);
        return $m[1] ?? '';
    }

    public function testRecoveryKeyBringsBackALostKeyFile(): void
    {
        $this->assertSame(302, $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery'])[0]);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('Save the recovery key', $html);

        [, , $html] = $this->http('GET', '/admin/recovery-key');
        $csrf = self::csrf($html);
        [$st, , $html] = $this->http('POST', '/admin/recovery-key', ['csrf' => $csrf, 'action' => 'show', 'password' => 'wrong']);
        $this->assertSame(403, $st);
        $this->assertDoesNotMatchRegularExpression('/[A-Z2-7]{4}-[A-Z2-7]{4}-/', $html);
        [$st, , $html] = $this->http('POST', '/admin/recovery-key', ['csrf' => $csrf, 'action' => 'show', 'password' => 'correct horse battery']);
        $this->assertSame(200, $st);
        $this->assertSame(1, preg_match('/(?:[A-Z2-7]{4}-){12}[A-Z2-7]{4}/', $html, $m));
        $recovery = $m[0];
        $this->assertSame(302, $this->http('POST', '/admin/recovery-key', ['csrf' => $csrf, 'action' => 'saved'])[0]);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringNotContainsString('Save the recovery key', $html);

        // The key file is lost: every page asks for the recovery key, apps get a clear error, no new key appears.
        unlink($this->dataDir . '/secret.key.php');
        [$st, , $html] = $this->http('GET', '/admin');
        $this->assertSame(503, $st);
        $this->assertStringContainsString('Recovery key needed', $html);
        [$st, , $body] = $this->http('POST', '/mcp');
        $this->assertSame(503, $st);
        $this->assertStringContainsString('recovery key', $body);
        $this->assertFileDoesNotExist($this->dataDir . '/secret.key.php');

        [$st, , $html] = $this->http('POST', '/recover', ['recovery_key' => 'AAAA-' . substr($recovery, 5)]);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('does not open this installation', $html);
        $this->assertFileDoesNotExist($this->dataDir . '/secret.key.php');

        [$st, , $html] = $this->http('POST', '/recover', ['recovery_key' => strtolower($recovery)]);
        $this->assertSame(200, $st);
        $this->assertStringContainsString('Installation restored', $html);
        [$st, , $html] = $this->http('GET', '/admin');
        $this->assertSame(200, $st, 'still signed in: sessions were never lost');
        $this->assertStringContainsString('alice@example.test', $html);
    }
}
