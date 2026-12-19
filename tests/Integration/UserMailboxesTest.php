<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Config;
use PHPUnit\Framework\TestCase;

/**
 * People who are not admins add mailboxes of their own when the installation allows it: up to a limit,
 * only on public mail servers, and they own what they add (or claim with its password).
 */
final class UserMailboxesTest extends TestCase
{
    private const BEN_PASSWORD = 'bens own long password';

    private LocalServer $server;
    private string $dataDir;

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        TestEnv::install($this->dataDir); // legacy admin "admin", mailboxes alice@ and bob@ on 127.0.0.1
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

    private function cfg(): Config
    {
        return Config::load(dirname(__DIR__, 2));
    }

    public function testUsersAddOwnMailboxes(): void
    {
        // The admin invites Ben as a normal user.
        $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery']);
        [, , $html] = $this->http('GET', '/admin/users');
        $adminCsrf = self::csrf($html);
        $this->assertStringContainsString('Everyone may add mailboxes of their own', $html);
        [, , $html] = $this->http('POST', '/admin/users', ['csrf' => $adminCsrf, 'action' => 'create', 'name' => 'Ben',
            'login' => 'ben@example.test', 'role' => 'user']);
        preg_match('~/invite\?t=([a-f0-9]{48})~', $html, $m);
        $this->http('POST', '/admin/users', ['csrf' => $adminCsrf, 'action' => 'create', 'name' => 'Zoe', 'login' => 'zoe@example.test', 'role' => 'user']);
        $admin = $this->server->cookies;
        $this->server->cookies = [];
        $this->http('POST', '/invite?t=' . $m[1], ['password' => self::BEN_PASSWORD, 'password2' => self::BEN_PASSWORD]);
        $ben = $this->server->cookies;
        $benId = (string) array_key_first(array_filter($this->cfg()->get('users'), fn ($u) => $u['login'] === 'ben@example.test'));

        // Off by default.
        [$st, , $html] = $this->http('GET', '/admin/account');
        $this->assertSame(403, $st);
        $this->assertStringContainsString('Only admins can add mailboxes', $html);

        // The admin allows it, one mailbox per person.
        $this->server->cookies = $admin;
        $this->http('POST', '/admin/users', ['csrf' => $adminCsrf, 'action' => 'settings', 'allow_user_mailboxes' => '1', 'max_mailboxes_per_user' => '1']);
        $this->assertTrue($this->cfg()->get('allow_user_mailboxes'));

        // Ben adds a new address. He may not point it at the server's own network.
        $this->server->cookies = $ben;
        [$st, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('Add your own mailbox', $html);
        [$st, , $html] = $this->http('GET', '/admin/account');
        $this->assertSame(200, $st);
        $csrf = self::csrf($html);
        [$st, , $html] = $this->http('POST', '/admin/account', ['csrf' => $csrf, 'action' => 'detect', 'email' => 'ben@example.test', 'password' => 'secret']);
        $this->assertSame(200, $st);
        $this->assertMatchesRegularExpression('~name="owners\[' . $benId . '\]" value="1" aria-label="[^"]*" checked~', $html, 'he owns what he adds');
        $form = ['csrf' => $csrf, 'action' => 'save', 'name' => 'Ben', 'language' => 'en', 'access' => [$benId => '1'], 'owners' => [$benId => '1'],
            'imap' => ['host' => TestEnv::HOST, 'port' => 3993, 'encryption' => 'ssl', 'username' => 'ben@example.test', 'skip_cert' => '1'],
            'smtp' => ['host' => 'localhost', 'port' => 3465, 'encryption' => 'ssl', 'username' => 'ben@example.test', 'skip_cert' => '1', 'same_password' => '1'],
            'save_anyway' => '1'];
        [$st, , $html] = $this->http('POST', '/admin/account', $form);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('IMAP: 127.0.0.1 points to a private or reserved address', $html);
        $this->assertStringContainsString('SMTP: localhost points to a private or reserved address', $html);
        $this->assertArrayNotHasKey('ben@example.test', $this->cfg()->accounts(), 'not even with "save anyway"');

        // Claiming bob@ with its password works (its servers were set by an admin) and counts towards his limit.
        [$st] = $this->http('POST', '/admin/account', ['csrf' => $csrf, 'action' => 'detect', 'email' => 'bob@example.test', 'password' => 'secret']);
        $this->assertSame(302, $st);
        $this->assertContains($benId, $this->cfg()->accounts()['bob@example.test']['owners']);
        $this->assertFalse($this->cfg()->accounts()['bob@example.test']['public_only']);
        [$st, , $html] = $this->http('GET', '/admin/account');
        $this->assertSame(403, $st);
        $this->assertStringContainsString('the most this site allows per person', $html);

        // As owner he changes who uses bob@ without touching the servers: the admin's server choice stays valid.
        [, , $html] = $this->http('GET', '/admin/account?email=bob%40example.test');
        $keep = ['csrf' => $csrf, 'action' => 'save', 'name' => 'Bob', 'language' => 'en', 'access' => [$benId => '1'], 'owners' => [$benId => '1', 'admin' => '1'],
            'imap' => ['host' => TestEnv::HOST, 'port' => 3993, 'encryption' => 'ssl', 'username' => 'bob@example.test', 'skip_cert' => '1'],
            'smtp' => ['host' => TestEnv::HOST, 'port' => 3465, 'encryption' => 'ssl', 'username' => 'bob@example.test', 'skip_cert' => '1'],
            'permissions' => ['send' => '1', 'move' => '1', 'delete' => '1', 'folders' => '1']];
        $this->assertSame(302, $this->http('POST', '/admin/account?email=bob%40example.test', $keep)[0]);
        $this->assertSame([$benId], (new \AnyMailMcp\Users($this->cfg()))->usersOf('bob@example.test'));
        $keep['access'] = [$benId => 'drafts'];
        $this->assertSame(302, $this->http('POST', '/admin/account?email=bob%40example.test', $keep)[0]);
        $this->assertSame('drafts', \AnyMailMcp\Users::levelOf($this->cfg()->get('users')[$benId] + ['levels' => []], 'bob@example.test'));
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('Your access: <b>read and drafts</b>', $html);

        // Sharing: Ben sees only people who already have access and types anyone else's login.
        [, , $html] = $this->http('GET', '/admin/account?email=bob%40example.test');
        $this->assertStringNotContainsString('zoe@example.test', $html, 'no list of everyone for people who are not admins');
        $this->assertStringContainsString('name="share_login"', $html);
        [$st, , $html] = $this->http('POST', '/admin/account?email=bob%40example.test', $keep + ['share_login' => 'nobody@example.test', 'share_level' => 'read']);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('Nobody signs in with nobody@example.test', $html);
        $this->assertSame(302, $this->http('POST', '/admin/account?email=bob%40example.test', $keep + ['share_login' => 'Zoe@Example.test', 'share_level' => 'read'])[0]);
        $zoe = (string) array_key_first(array_filter($this->cfg()->get('users'), fn ($u) => $u['login'] === 'zoe@example.test'));
        $this->assertSame('read', \AnyMailMcp\Users::levelOf($this->cfg()->get('users')[$zoe] + ['levels' => []], 'bob@example.test'));
        $keep['access'][$zoe] = 'read';

        // Changing a server (with the password) makes the mailbox public-only: a private host is refused.
        $keep['imap']['port'] = 3994;
        $keep['imap']['password'] = 'secret';
        [$st, , $html] = $this->http('POST', '/admin/account?email=bob%40example.test', $keep + ['save_anyway' => '1']);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('private or reserved address', $html);
        $this->assertSame(3993, $this->cfg()->accounts()['bob@example.test']['imap']['port']);
    }
}
