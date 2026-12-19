<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\NetGuard;
use AnyMailMcp\RateLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NetGuardTest extends TestCase
{
    public static function addresses(): array
    {
        return [
            ['127.0.0.1', false], ['10.0.0.5', false], ['172.16.3.4', false], ['192.168.1.1', false], ['169.254.169.254', false],
            ['100.64.0.1', false], ['0.0.0.0', false], ['198.18.0.1', false], ['::1', false], ['fd12::1', false], ['fe80::1', false],
            ['::ffff:10.0.0.1', false], ['64:ff9b::a00:1', false],
            ['8.8.8.8', true], ['185.199.108.153', true], ['2606:4700:4700::1111', true],
        ];
    }

    #[DataProvider('addresses')]
    public function testPublicAddresses(string $ip, bool $public): void
    {
        $this->assertSame($public, NetGuard::isPublicIp($ip), $ip);
    }

    public function testPrivateHostsAreRefused(): void
    {
        $this->assertNotNull(NetGuard::hostProblem('localhost'));
        $this->assertNotNull(NetGuard::hostProblem('127.0.0.1'));
        $this->assertNotNull(NetGuard::hostProblem('[::1]'));
        $this->assertNotNull(NetGuard::hostProblem('no-such-host.invalid'));
        $this->assertNull(NetGuard::hostProblem('8.8.8.8'));
    }

    public function testRateLimit(): void
    {
        $dir = sys_get_temp_dir() . '/amm-rl-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $rl = new RateLimit($dir);
        $this->assertTrue($rl->hit('a', 2, 60));
        $this->assertTrue($rl->hit('a', 2, 60));
        $this->assertFalse($rl->hit('a', 2, 60));
        $this->assertTrue($rl->hit('b', 2, 60), 'per key');
        @unlink($dir . '/ratelimit.php');
        @rmdir($dir);
    }
}
