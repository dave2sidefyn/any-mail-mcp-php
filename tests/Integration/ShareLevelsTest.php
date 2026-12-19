<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use AnyMailMcp\Users;
use PHPUnit\Framework\TestCase;

/** Owners share a mailbox read only, with drafts, or fully; the mailbox permissions stay the upper limit. */
final class ShareLevelsTest extends TestCase
{
    private const A = 'alice@example.test';

    private string $dataDir;
    private Config $cfg;
    private Users $users;
    /** @var array<string, string> name => id */
    private array $ids = [];

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
        $this->dataDir = TestEnv::dataDir();
        TestEnv::install($this->dataDir, ['send' => true, 'move' => true, 'delete' => false, 'folders' => true]);
        TestEnv::resetMailbox('alice');
        $this->cfg = Config::load(dirname(__DIR__, 2));
        $this->users = new Users($this->cfg);
        $this->users->migrateLegacy();
        $this->users->migrateOwners();
        foreach (['rita', 'dora', 'fred'] as $n) {
            $this->ids[$n] = $this->users->create(ucfirst($n), $n . '@example.test', 'user', [], 'a long enough password')[0];
        }
        $this->users->setMailboxUsers(self::A, array_values($this->ids), [$this->ids['rita'] => 'read', $this->ids['dora'] => 'drafts', $this->ids['fred'] => 'full']);
    }

    protected function tearDown(): void
    {
        if (isset($this->dataDir)) {
            TestEnv::rmrf($this->dataDir);
        }
    }

    private function tools(string $who): Tools
    {
        $cfg = Config::load(dirname(__DIR__, 2));
        return Tools::create($cfg, new Crypto($cfg->dataDir), 'https://mail.example.test', (new Users($cfg))->get($this->ids[$who]));
    }

    private function denied(string $who, string $tool, array $args, string $expect): void
    {
        try {
            $this->tools($who)->call($tool, $args);
            $this->fail($who . ' may not ' . $tool);
        } catch (UserError $e) {
            $this->assertStringContainsString($expect, $e->getMessage());
        }
    }

    public function testLevels(): void
    {
        $draft = ['account' => self::A, 'to' => 'x@example.test', 'subject' => 'Levels', 'body' => 'Hi'];

        // Full: what the mailbox allows (no deleting here).
        $acc = $this->tools('fred')->call('list_accounts', [])['accounts'][0];
        $this->assertSame(['full', true, false], [$acc['access'], $acc['can_send'], $acc['can_delete']]);
        $uid = $this->tools('fred')->call('save_draft', $draft)['uid'];
        $this->denied('fred', 'delete_messages', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid], 'owner of the mailbox can enable');

        // Drafts: drafts and flags, never send, move or manage folders.
        $acc = $this->tools('dora')->call('list_accounts', [])['accounts'][0];
        $this->assertSame(['drafts', false, true], [$acc['access'], $acc['can_send'], $acc['can_write_drafts_and_flags']]);
        $this->assertTrue($this->tools('dora')->call('save_draft', $draft)['saved_as_draft']);
        $this->tools('dora')->call('set_flags', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'flagged' => true]);
        $this->denied('dora', 'send_message', $draft, 'your access to alice@example.test is "read and drafts"');
        $this->denied('dora', 'send_draft', ['account' => self::A, 'uid' => $uid], '"read and drafts"');
        $this->denied('dora', 'reply_message', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'body' => 'x', 'send' => true], '"read and drafts"');
        $this->denied('dora', 'move_messages', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'target_folder' => 'INBOX'], '"read and drafts"');
        $this->denied('dora', 'create_folder', ['account' => self::A, 'folder' => 'Dora'], '"read and drafts"');

        // Read only: reading and searching, nothing that changes the mailbox.
        $this->assertSame('read', $this->tools('rita')->call('list_accounts', [])['accounts'][0]['access']);
        $this->assertNotEmpty($this->tools('rita')->call('list_messages', ['account' => self::A, 'folder' => 'Drafts'])['messages']);
        $this->assertSame('Levels', $this->tools('rita')->call('read_message', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'mark_seen' => true])['subject']);
        $this->denied('rita', 'save_draft', $draft, 'is "read only"');
        $this->denied('rita', 'set_flags', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'seen' => false], 'is "read only"');
        $this->denied('rita', 'reply_message', ['account' => self::A, 'folder' => 'Drafts', 'uid' => $uid, 'body' => 'x'], 'is "read only"');

        // An approved e-mail is sent only if the person who asked may still send.
        $this->users->setMailboxUsers(self::A, array_values($this->ids), [$this->ids['fred'] => 'drafts']);
        $tools = $this->tools('fred');
        $item = ['message' => "From: alice@example.test\r\nTo: x@example.test\r\nSubject: held\r\n\r\nHi", 'recipients' => ['x@example.test'], 'draft' => null];
        try {
            $tools->outbox()->sendApproved($tools->mail()->account(self::A), $item);
            $this->fail('sent although Fred may no longer send');
        } catch (UserError $e) {
            $this->assertStringContainsString('"read and drafts"', $e->getMessage());
        }

        // Taking access away forgets the level; giving it again starts at full.
        $this->users->setMailboxUsers(self::A, [$this->ids['fred']]);
        $this->assertSame([], (new Users(Config::load(dirname(__DIR__, 2))))->get($this->ids['rita'])['levels']);
        $this->users->setMailboxUsers(self::A, [$this->ids['fred'], $this->ids['rita']]);
        $this->assertSame('full', Users::levelOf($this->users->get($this->ids['rita']), self::A));
        $this->assertSame('drafts', Users::levelOf($this->users->get($this->ids['fred']), self::A), 'others keep theirs');
    }
}
