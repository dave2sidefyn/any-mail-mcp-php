<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\KeyMissing;
use AnyMailMcp\Tests\Integration\TestEnv;
use PHPUnit\Framework\TestCase;

/** The configuration is stored encrypted; a lost key is never silently replaced, and the recovery key brings it back. */
final class ConfigEncryptionTest extends TestCase
{
    private string $dir;
    private string|false $env;

    protected function setUp(): void
    {
        $this->dir = TestEnv::dataDir();
        $this->env = getenv('ANY_MAIL_MCP_DATA');
        putenv('ANY_MAIL_MCP_DATA=' . $this->dir);
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? 'ANY_MAIL_MCP_DATA' : 'ANY_MAIL_MCP_DATA=' . $this->env);
        TestEnv::rmrf($this->dir);
    }

    private function saveSample(): Config
    {
        $cfg = Config::load(dirname(__DIR__, 2));
        $cfg->set('users', ['u1' => ['name' => 'Ben Keller', 'login' => 'ben@example.test', 'role' => 'admin']]);
        $cfg->set('accounts', ['info@example.test' => ['name' => 'Acme']]);
        $cfg->save();
        return $cfg;
    }

    public function testSavedConfigurationIsEncrypted(): void
    {
        $this->saveSample();
        $raw = (string) file_get_contents($this->dir . '/config.php');
        $this->assertStringStartsWith("<?php exit; ?>\n" . Crypto::PREFIX, $raw);
        foreach (['Ben Keller', 'ben@example.test', 'info@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $cfg = Config::load(dirname(__DIR__, 2));
        $this->assertSame('Ben Keller', $cfg->get('users')['u1']['name']);
        $this->assertTrue($cfg->isInstalled());
    }

    public function testOlderPlainConfigurationIsReadAndEncryptedOnNextSave(): void
    {
        @mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/config.php', "<?php\nreturn " . var_export(['users' => ['u1' => ['name' => 'Old Admin']]], true) . ";\n");
        $cfg = Config::load(dirname(__DIR__, 2));
        $this->assertSame('Old Admin', $cfg->get('users')['u1']['name']);
        $cfg->save();
        $this->assertStringNotContainsString('Old Admin', (string) file_get_contents($this->dir . '/config.php'));
        $this->assertSame('Old Admin', Config::read($this->dir)['users']['u1']['name']);
    }

    public function testLostKeyIsNeverReplacedAndTheRecoveryKeyRestoresIt(): void
    {
        $this->saveSample();
        $recovery = (new Crypto($this->dir))->recoveryKey();
        $this->assertMatchesRegularExpression('/^([A-Z2-7]{4}-){12}[A-Z2-7]{4}$/', $recovery);
        $this->assertSame(hex2bin((string) (require $this->dir . '/secret.key.php')), Crypto::keyFromRecovery(strtolower(str_replace('-', ' ', $recovery))));

        unlink($this->dir . '/secret.key.php');
        $this->resetKeyCache();
        try {
            Config::read($this->dir);
            $this->fail('a missing key must stop the configuration from loading');
        } catch (KeyMissing) {
        }
        $this->assertFileDoesNotExist($this->dir . '/secret.key.php', 'no new key that would lock the old data away');

        $this->assertNull(Crypto::keyFromRecovery('ABCD-EFGH'));
        (new Crypto($this->dir))->restore((string) Crypto::keyFromRecovery($recovery));
        $this->resetKeyCache();
        $this->assertSame('Ben Keller', Config::read($this->dir)['users']['u1']['name']);
    }

    public function testWrongKeyIsReportedAsMissingKey(): void
    {
        $this->saveSample();
        file_put_contents($this->dir . '/secret.key.php', "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n");
        $this->resetKeyCache();
        $this->expectException(KeyMissing::class);
        Config::read($this->dir);
    }

    private function resetKeyCache(): void
    {
        (new \ReflectionProperty(Crypto::class, 'keys'))->setValue(null, []);
    }
}
