<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\Approvals;
use AnyMailMcp\Config;
use PHPUnit\Framework\TestCase;

/**
 * Mailboxes belong to their owners. Another admin of the same installation sees that they exist,
 * but cannot open their settings, give themselves access, read their activity or approvals, or send
 * the stored password to another server. Knowing the mailbox password makes them an owner.
 */
final class OwnershipFlowTest extends TestCase
{
    private const CARLA_PASSWORD = 'carlas own long password';

    private LocalServer $server;
    private string $dataDir;

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        TestEnv::install($this->dataDir); // legacy admin "admin", mailboxes alice@ and bob@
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

    public function testAdminsDoNotSeeOtherPeoplesMailboxes(): void
    {
        // Existing mailboxes become owned by the admins of that moment: nothing changes for them.
        $this->assertSame(302, $this->http('POST', '/admin/login', ['login' => 'admin', 'password' => 'correct horse battery'])[0]);
        $this->assertSame(['admin'], $this->cfg()->accounts()['alice@example.test']['owners']);
        [$st, , $html] = $this->http('GET', '/admin/account?email=alice%40example.test');
        $this->assertSame(200, $st, 'the owner opens the settings');
        $csrf = self::csrf($html);

        // A changed server gets the stored password only when it is typed again.
        $form = ['csrf' => $csrf, 'action' => 'save', 'name' => 'Alice', 'language' => 'de', 'access' => ['admin' => '1'], 'owners' => ['admin' => '1'],
            'imap' => ['host' => '127.0.0.2', 'port' => 3993, 'encryption' => 'ssl', 'username' => 'alice@example.test', 'skip_cert' => '1'],
            'smtp' => ['host' => TestEnv::HOST, 'port' => 3465, 'encryption' => 'ssl', 'username' => 'alice@example.test', 'skip_cert' => '1'],
            'save_anyway' => '1'];
        [$st, , $html] = $this->http('POST', '/admin/account?email=alice%40example.test', $form);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('enter the IMAP password again', $html);
        $this->assertSame('127.0.0.1', $this->cfg()->accounts()['alice@example.test']['imap']['host'], 'nothing saved');
        $form['owners'] = [];
        $form['imap']['host'] = TestEnv::HOST;
        [$st, , $html] = $this->http('POST', '/admin/account?email=alice%40example.test', $form);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('at least one owner', $html);

        // Something to hide: activity and a held-back e-mail in bob@, by the first admin.
        (new ActivityLog($this->dataDir))->add('Claude', 'send_message', 'bob@example.test', 'to: x@y.test · "Secret salary talk"', null, 'admin', 'Admin');
        (new Approvals($this->dataDir))->add(['user' => 'admin', 'user_name' => 'Admin', 'app' => 'Claude', 'account' => 'bob@example.test',
            'kind' => 'tool', 'reason' => 'large deletion', 'tool' => 'delete_messages', 'args' => [],
            'summary' => ['description' => 'Delete the board minutes']]);

        // The first admin invites a second admin, Carla.
        [, , $html] = $this->http('GET', '/admin/users');
        [, , $html] = $this->http('POST', '/admin/users', ['csrf' => self::csrf($html), 'action' => 'create', 'name' => 'Carla',
            'login' => 'carla@example.test', 'role' => 'admin']);
        $this->assertSame(1, preg_match('~/invite\?t=([a-f0-9]{48})~', $html, $m));
        $this->server->cookies = [];
        $this->http('POST', '/invite?t=' . $m[1], ['password' => self::CARLA_PASSWORD, 'password2' => self::CARLA_PASSWORD]);
        $carla = (string) array_key_first(array_filter($this->cfg()->get('users'), fn ($u) => $u['login'] === 'carla@example.test'));

        // Carla sees that the mailboxes exist – not their unread counts, settings, activity or approvals.
        [, , $html] = $this->http('GET', '/admin');
        $csrf = self::csrf($html);
        $this->assertStringContainsString('Other mailboxes on this site', $html);
        $this->assertStringContainsString('bob@example.test', $html);
        $this->assertDoesNotMatchRegularExpression('~\d+ unread~', $html);
        $this->assertSame(403, $this->http('GET', '/admin/account?email=bob%40example.test')[0]);
        $this->assertSame(403, $this->http('POST', '/admin/account?email=bob%40example.test', ['csrf' => $csrf] + $form)[0]);
        $this->assertSame(403, $this->http('POST', '/admin/account?email=bob%40example.test', ['csrf' => $csrf, 'action' => 'remove'])[0],
            'owned mailboxes are not removed by other admins');
        $this->assertSame(404, $this->http('GET', '/admin/signature?email=bob%40example.test')[0]);
        [, , $html] = $this->http('GET', '/admin/activity');
        $this->assertStringNotContainsString('Secret salary talk', $html);
        [, , $html] = $this->http('GET', '/admin/approvals');
        $this->assertStringNotContainsString('board minutes', $html);
        [, , $html] = $this->http('GET', '/admin/stats');
        $this->assertStringContainsString('Plus <b>1</b> action in mailboxes you don\'t own', $html, 'admins get only a total');
        $this->assertStringNotContainsString('bob@example.test', $html);

        // She cannot give herself access under People either.
        $this->http('POST', '/admin/users', ['csrf' => $csrf, 'action' => 'update', 'id' => $carla, 'role' => 'admin',
            'mailboxes' => ['bob@example.test' => '1', 'alice@example.test' => '1']]);
        $this->assertSame([], $this->cfg()->get('users')[$carla]['mailboxes']);

        // Adding an existing address: a wrong password reveals nothing, the right one makes her an owner.
        [$st, , $html] = $this->http('POST', '/admin/account', ['csrf' => $csrf, 'action' => 'detect', 'email' => 'bob@example.test', 'password' => 'guess']);
        $this->assertSame(400, $st);
        $this->assertStringContainsString('Ask an owner', $html);
        $this->assertNotContains($carla, $this->cfg()->accounts()['bob@example.test']['owners']);
        [$st, $h] = $this->http('POST', '/admin/account', ['csrf' => $csrf, 'action' => 'detect', 'email' => 'bob@example.test', 'password' => 'secret']);
        $this->assertSame(302, $st);
        $this->assertStringContainsString('email=bob%40example.test', $h['location']);
        $this->assertSame(['admin', $carla], $this->cfg()->accounts()['bob@example.test']['owners']);
        $this->assertContains('bob@example.test', $this->cfg()->get('users')[$carla]['mailboxes']);
        [, , $html] = $this->http('GET', '/admin/activity');
        $this->assertStringContainsString('Secret salary talk', $html, 'owners see all activity of their mailbox');
        [, , $html] = $this->http('GET', '/admin/approvals');
        $this->assertStringContainsString('board minutes', $html);

        // Carla makes a password reset link for the first admin and uses it herself: that opens no mailbox.
        [, , $html] = $this->http('POST', '/admin/users', ['csrf' => $csrf, 'action' => 'invite', 'id' => 'admin']);
        $this->assertSame(1, preg_match('~/invite\?t=([a-f0-9]{48})~', $html, $m));
        $this->server->cookies = [];
        $this->assertSame(302, $this->http('POST', '/invite?t=' . $m[1], ['password' => 'taken over by carla', 'password2' => 'taken over by carla'])[0]);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('is paused', $html);
        $this->assertStringNotContainsString('Secret salary talk', $this->http('GET', '/admin/activity')[2]);
        $this->assertSame(403, $this->http('GET', '/admin/account?email=alice%40example.test')[0], 'ownership paused too');
        $admin = $this->cfg()->get('users')['admin'];
        $this->assertSame([], $admin['mailboxes']);
        $this->assertSame(['alice@example.test', 'bob@example.test'], $admin['held']['owned']);
        $this->assertSame([$carla], $this->cfg()->accounts()['bob@example.test']['owners']);

        // An owner gives access back in the mailbox settings; that ends the pause for that mailbox.
        $this->server->cookies = [];
        $this->http('POST', '/admin/login', ['login' => 'carla@example.test', 'password' => self::CARLA_PASSWORD]);
        [, , $html] = $this->http('GET', '/admin/account?email=bob%40example.test');
        $this->assertStringContainsString('Paused: their password was reset', $html);
        $csrf = self::csrf($html);
        $restore = ['csrf' => $csrf, 'action' => 'save', 'name' => 'Bob', 'language' => 'en',
            'access' => ['admin' => '1', $carla => '1'], 'owners' => [$carla => '1', 'admin' => '1'],
            'imap' => ['host' => TestEnv::HOST, 'port' => 3993, 'encryption' => 'ssl', 'username' => 'bob@example.test', 'skip_cert' => '1'],
            'smtp' => ['host' => TestEnv::HOST, 'port' => 3465, 'encryption' => 'ssl', 'username' => 'bob@example.test', 'skip_cert' => '1'],
            'permissions' => ['send' => '1', 'move' => '1', 'delete' => '1', 'folders' => '1']];
        $this->assertSame(302, $this->http('POST', '/admin/account?email=bob%40example.test', $restore)[0]);
        $admin = $this->cfg()->get('users')['admin'];
        $this->assertSame(['bob@example.test'], $admin['mailboxes']);
        $this->assertSame(['alice@example.test'], $admin['held']['owned']);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('Admin (paused)', $html, 'alice@ is not orphaned while its owner is paused');
        $this->assertSame(403, $this->http('POST', '/admin/account?email=alice%40example.test', ['csrf' => $csrf, 'action' => 'remove'])[0]);

        // When the last owner leaves, the mailbox has nobody; an admin may remove it (or take it over with the password).
        $this->http('POST', '/admin/users', ['csrf' => $csrf, 'action' => 'remove', 'id' => 'admin']);
        $this->assertSame([], $this->cfg()->accounts()['alice@example.test']['owners']);
        $this->assertSame([$carla], $this->cfg()->accounts()['bob@example.test']['owners']);
        [, , $html] = $this->http('GET', '/admin');
        $this->assertStringContainsString('nobody', $html);
        $this->assertSame(403, $this->http('GET', '/admin/account?email=alice%40example.test')[0]);
        $this->assertSame(302, $this->http('POST', '/admin/account?email=alice%40example.test', ['csrf' => $csrf, 'action' => 'remove'])[0]);
        $this->assertArrayNotHasKey('alice@example.test', $this->cfg()->accounts());
    }
}
