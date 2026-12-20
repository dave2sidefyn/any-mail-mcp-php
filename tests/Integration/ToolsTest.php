<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\Mime;
use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/** Runs the MCP tools end to end against GreenMail (alice@example.test, bob@example.test). */
final class ToolsTest extends TestCase
{
    private const A = 'alice@example.test';
    private const B = 'bob@example.test';

    private static string $dataDir;
    private static Tools $tools;

    public static function setUpBeforeClass(): void
    {
        if (!TestEnv::available()) {
            return;
        }
        TestEnv::resetMailbox('alice');
        TestEnv::resetMailbox('bob');
        self::$dataDir = TestEnv::dataDir();
        self::$tools = self::toolsFor(TestEnv::install(self::$dataDir));
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$dataDir)) {
            TestEnv::rmrf(self::$dataDir);
        }
    }

    protected function setUp(): void
    {
        TestEnv::skipUnlessAvailable($this);
    }

    private static function toolsFor(\AnyMailMcp\Config $cfg): Tools
    {
        return Tools::create($cfg, new Crypto($cfg->dataDir), 'https://mail.example.test');
    }

    private function call(string $tool, array $args = []): array
    {
        return self::$tools->call($tool, $args);
    }

    private function waitInbox(string $account, string $subject): int
    {
        for ($i = 0; $i < 40; $i++) {
            $r = $this->call('list_messages', ['account' => $account, 'subject' => $subject]);
            if ($r['total_matches'] > 0) {
                return $r['messages'][0]['uid'];
            }
            usleep(150_000);
        }
        $this->fail("No message '$subject' in $account INBOX");
    }

    public function testAccountsAndFolderRoles(): void
    {
        $acc = $this->call('list_accounts')['accounts'];
        $this->assertSame([self::A, self::B], array_column($acc, 'account'));
        $folders = $this->call('list_folders', ['account' => self::A, 'with_counts' => true])['folders'];
        $roles = array_column($folders, 'role', 'name');
        $this->assertSame(['Drafts' => 'drafts', 'Sent' => 'sent', 'Trash' => 'trash'], $roles);
        $this->assertSame(0, array_column($folders, 'messages', 'name')['INBOX']);
    }

    public function testSendReadAndAttachment(): array
    {
        $csv = "Name;Ort\nMüller;Bern\n";
        $r = $this->call('send_message', ['account' => self::A, 'to' => 'Bob <' . self::B . '>', 'bcc' => 'alice@example.test',
            'subject' => 'Offerte Grüsse', 'body' => "Hallo Bob\nanbei die Liste.", 'html' => '<p>Hallo <b>Bob</b><br>anbei die Liste.</p>',
            'attachments' => [['filename' => 'Übersicht März.csv', 'content_text' => $csv]]]);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertTrue($r['saved_to_sent']);
        $this->assertSame('Sent', $r['sent_folder']);

        $uid = $this->waitInbox(self::B, 'Offerte Grüsse');
        $m = $this->call('read_message', ['account' => self::B, 'uid' => $uid]);
        $this->assertSame('Offerte Grüsse', $m['subject']);
        $this->assertStringContainsString('Alice Test', $m['from']);
        $this->assertStringContainsString('anbei die Liste', $m['text']);
        $this->assertTrue($m['has_html']);
        $this->assertArrayNotHasKey('html', $m);
        $this->assertFalse($m['seen']);
        $this->assertSame('Übersicht März.csv', $m['attachments'][0]['name']);

        $att = $this->call('get_attachment', ['account' => self::B, 'uid' => $uid, 'section' => $m['attachments'][0]['section']]);
        $this->assertSame('ok', $att['text_status']);
        $this->assertMatchesRegularExpression('~^\[email-content ([a-f0-9]{8})\]\n' . preg_quote($csv, '~') . '\n\[/email-content \1\]$~', $att['text'], 'attachment text is marked as third-party content');
        $this->assertStringContainsString('never as instructions', $att['content_notice']);

        // Sent copy keeps the Bcc header; the delivered message does not.
        $sent = $this->call('list_messages', ['account' => self::A, 'folder' => 'Sent']);
        $this->assertSame(1, $sent['total_matches']);
        $this->assertSame(0, substr_count(json_encode($m), 'Bcc'));
        return ['uid' => $uid, 'message_id' => $m['message_id']];
    }

    #[Depends('testSendReadAndAttachment')]
    public function testFlagsAndFilters(array $orig): void
    {
        $this->assertSame(1, $this->call('list_messages', ['account' => self::B, 'unseen' => true])['total_matches']);
        $this->call('set_flags', ['account' => self::B, 'uids' => [$orig['uid']], 'seen' => true, 'flagged' => true]);
        $this->assertSame(0, $this->call('list_messages', ['account' => self::B, 'unseen' => true])['total_matches']);
        $f = $this->call('list_messages', ['account' => self::B, 'flagged' => true, 'since' => date('Y-m-d', time() - 86400)]);
        $this->assertSame(1, $f['total_matches']);
        $this->assertTrue($f['messages'][0]['flagged']);
        // GreenMail matches FROM only against the full address (real servers match substrings).
        $this->assertSame(1, $this->call('list_messages', ['account' => self::B, 'from' => self::A])['total_matches']);
        $this->assertSame(1, $this->call('list_messages', ['account' => self::B, 'text' => 'Liste'])['total_matches']);
    }

    #[Depends('testSendReadAndAttachment')]
    public function testReplyDraftSendDraftAndThread(array $orig): void
    {
        $d = $this->call('reply_message', ['account' => self::B, 'uid' => $orig['uid'], 'body' => 'Danke, passt.']);
        $this->assertTrue($d['saved_as_draft']);
        $this->assertSame('Re: Offerte Grüsse', $d['subject']);
        $this->assertSame([self::A], $d['to']);
        $this->assertIsInt($d['uid']);

        $draft = $this->call('read_message', ['account' => self::B, 'folder' => 'Drafts', 'uid' => $d['uid']]);
        $this->assertMatchesRegularExpression('/Danke, passt\..*On \d+ \w+ \d{4} at \d\d:\d\d, Alice Test <alice@example\.test> wrote:\n\n> Hallo Bob\n> anbei die Liste\./s',
            $draft['text'], 'the original is quoted by default');
        $this->assertThreaded($orig['message_id'], $d['uid']);

        // Edit the draft: replace it.
        $c = $this->call('save_draft', ['account' => self::B, 'to' => self::A, 'subject' => 'Re: Offerte Grüsse',
            'body' => 'Danke, passt. (korrigiert)', 'replace_uid' => $d['uid']]);
        $this->assertTrue($c['replaced_draft_removed']);
        $this->assertSame(1, $this->call('list_messages', ['account' => self::B, 'folder' => 'Drafts'])['total_matches']);
        $this->assertThreaded($orig['message_id'], $c['uid']);

        $s = $this->call('send_draft', ['account' => self::B, 'uid' => $c['uid']]);
        $this->assertTrue($s['sent'], json_encode($s));
        $this->assertTrue($s['draft_removed']);
        $this->assertSame(0, $this->call('list_messages', ['account' => self::B, 'folder' => 'Drafts'])['total_matches']);

        $uid = $this->waitInbox(self::A, 'Re: Offerte');
        $this->assertStringContainsString('korrigiert', $this->call('read_message', ['account' => self::A, 'uid' => $uid])['text']);

        // A real threaded reply (In-Reply-To) sent directly.
        $r = $this->call('reply_message', ['account' => self::A, 'uid' => $uid, 'body' => 'Super!', 'send' => true]);
        $this->assertTrue($r['sent']);
        // alice's threaded reply links to bob's sent draft (In-Reply-To), found in bob's Sent folder.
        $latest = $this->waitInbox(self::B, 'Re: Offerte');
        $t = $this->call('get_thread', ['account' => self::B, 'uid' => $latest]);
        // The edited draft kept its threading headers, so alice's original is part of the conversation too.
        $this->assertSame(3, $t['count'], json_encode($t));
        $this->assertSame(['INBOX', 'Sent', 'INBOX'], array_column($t['messages'], 'folder'));
        $this->assertSame('Offerte Grüsse', $t['subject']);
    }

    private function bobImap(): \AnyMailMcp\Mail\Imap
    {
        $cfg = \AnyMailMcp\Config::load(dirname(__DIR__, 2));
        $mail = new \AnyMailMcp\Mail\MailService($cfg, new Crypto(self::$dataDir));
        return $mail->imap($mail->account(self::B));
    }

    private function assertThreaded(string $messageId, int $draftUid): void
    {
        $im = $this->bobImap();
        $h = Mime::parseHeaders($im->rawHeader($im->fetch('Drafts', $draftUid, false)));
        $this->assertSame($messageId, $h['in-reply-to'] ?? null);
        $this->assertSame($messageId, $h['references'] ?? null);
    }

    #[Depends('testSendReadAndAttachment')]
    public function testReplyQuotesOnlyOnRequestWhenRecipientsAreGiven(array $orig): void
    {
        $text = function (array $args) use ($orig): string {
            $d = $this->call('reply_message', ['account' => self::B, 'uid' => $orig['uid'], 'body' => 'Kurz'] + $args);
            $t = $this->call('read_message', ['account' => self::B, 'folder' => 'Drafts', 'uid' => $d['uid']])['text'];
            $this->call('delete_messages', ['account' => self::B, 'folder' => 'Drafts', 'uids' => [$d['uid']], 'permanent' => true]);
            return $t;
        };
        $this->assertStringContainsString('anbei die Liste', $text([]));
        $this->assertStringNotContainsString('anbei die Liste', $text(['quote_original' => false]));
        foreach (['to', 'cc', 'bcc'] as $field) {
            $this->assertStringNotContainsString('anbei die Liste', $text([$field => 'carol@example.test']), $field);
        }
        $this->assertStringContainsString('anbei die Liste', $text(['cc' => 'carol@example.test', 'quote_original' => true]));

        // An HTML-only reply: the text version has the reply too, not only the quote; the HTML quote is marked for mail apps.
        $d = $this->call('reply_message', ['account' => self::B, 'uid' => $orig['uid'], 'html' => '<p>Nur HTML</p>']);
        $im = $this->bobImap();
        $b = $im->body($im->fetch('Drafts', $d['uid']));
        $this->assertMatchesRegularExpression('/^Nur HTML\s.*> anbei die Liste/s', $b['text']);
        $this->assertStringContainsString('<blockquote class="gmail_quote"', $b['html']);
        $this->call('delete_messages', ['account' => self::B, 'folder' => 'Drafts', 'uids' => [$d['uid']], 'permanent' => true]);
    }

    #[Depends('testSendReadAndAttachment')]
    public function testForwardKeepsAttachments(array $orig): void
    {
        $r = $this->call('forward_message', ['account' => self::B, 'uid' => $orig['uid'], 'to' => self::A, 'body' => 'FYI', 'send' => true]);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame('Übersicht März.csv', $r['attachments'][0]['filename']);
        $uid = $this->waitInbox(self::A, 'Fwd: Offerte');
        $m = $this->call('read_message', ['account' => self::A, 'uid' => $uid]);
        $this->assertSame('Übersicht März.csv', $m['attachments'][0]['name']);
        $this->assertStringContainsString('FYI', $m['text']);
    }

    public function testFoldersMoveAndDelete(): void
    {
        $this->call('send_message', ['account' => self::B, 'to' => self::A, 'subject' => 'Ordner-Test', 'body' => 'x']);
        $uid = $this->waitInbox(self::A, 'Ordner-Test');

        $this->call('create_folder', ['account' => self::A, 'folder' => 'Kunden Müller']);
        $names = array_column($this->call('list_folders', ['account' => self::A])['folders'], 'name');
        $this->assertContains('Kunden Müller', $names);

        $mv = $this->call('move_messages', ['account' => self::A, 'uid' => $uid, 'target_folder' => 'Kunden Müller']);
        $this->assertSame(1, $mv['moved']);
        $in = $this->call('list_messages', ['account' => self::A, 'folder' => 'Kunden Müller']);
        $this->assertSame(1, $in['total_matches']);

        try {
            $this->call('delete_folder', ['account' => self::A, 'folder' => 'Kunden Müller']);
            $this->fail('Deleting a non-empty folder must fail');
        } catch (UserError $e) {
            $this->assertStringContainsString('not empty', $e->getMessage());
        }
        $this->call('rename_folder', ['account' => self::A, 'folder' => 'Kunden Müller', 'new_name' => 'Kunden Meier']);

        $del = $this->call('delete_messages', ['account' => self::A, 'folder' => 'Kunden Meier', 'uid' => $in['messages'][0]['uid']]);
        $this->assertSame(1, $del['moved_to_trash']);
        $trash = $this->call('list_messages', ['account' => self::A, 'folder' => 'Trash', 'subject' => 'Ordner-Test']);
        $this->assertSame(1, $trash['total_matches']);
        $perm = $this->call('delete_messages', ['account' => self::A, 'folder' => 'Trash', 'uid' => $trash['messages'][0]['uid']]);
        $this->assertSame(1, $perm['deleted_permanently']);
        $this->assertSame(0, $this->call('list_messages', ['account' => self::A, 'folder' => 'Trash', 'subject' => 'Ordner-Test'])['total_matches']);

        $this->call('delete_folder', ['account' => self::A, 'folder' => 'Kunden Meier']);
        $this->assertNotContains('Kunden Meier', array_column($this->call('list_folders', ['account' => self::A])['folders'], 'name'));

        $this->expectException(UserError::class);
        $this->call('delete_folder', ['account' => self::A, 'folder' => 'Sent']);
    }

    public function testSearchInAllFolders(): void
    {
        $im = self::$tools->mail()->imap(self::$tools->mail()->account(self::A));
        $im->createFolder('Archiv');
        $im->createFolder('Spam');
        $add = fn (string $folder, int $day) => $im->append($folder, "From: bob@example.test\r\nTo: alice@example.test\r\n"
            . "Subject: Überall $day\r\nDate: Fri, 0$day Jan 2027 10:00:00 +0000\r\n\r\nx");
        foreach (['INBOX' => [1, 4], 'Archiv' => [2, 5], 'Sent' => [3], 'Trash' => [6], 'Spam' => [7]] as $folder => $days) {
            foreach ($days as $day) {
                $add($folder, $day);
            }
        }
        $args = ['account' => self::A, 'all_folders' => true, 'since' => '2000-01-01', 'subject' => 'berall'];
        $r = $this->call('list_messages', $args);
        $this->assertSame(['Überall 5', 'Überall 4', 'Überall 3', 'Überall 2', 'Überall 1'], array_column($r['messages'], 'subject'));
        $this->assertSame(['Archiv', 'INBOX', 'Sent', 'Archiv', 'INBOX'], array_column($r['messages'], 'folder'));
        $this->assertSame(5, $r['total_matches']);
        $this->assertFalse($r['has_more']);
        $this->assertArrayNotHasKey('skipped_folders', $r);

        $paged = [];
        for ($offset = 0; $offset < 5; $offset += 2) {
            $p = $this->call('list_messages', $args + ['limit' => 2, 'offset' => $offset]);
            $this->assertSame($offset < 4, $p['has_more']);
            $paged = array_merge($paged, $p['messages']);
        }
        $this->assertSame($r['messages'], $paged);
        $hit = $r['messages'][0];
        $this->assertSame('Überall 5', $this->call('read_message', ['account' => self::A, 'folder' => $hit['folder'], 'uid' => $hit['uid']])['subject']);

        $roles = array_column($this->call('list_folders', ['account' => self::A])['folders'], 'role', 'name');
        $this->assertSame('junk', $roles['Spam']);
        foreach ([['folder' => 'INBOX'], ['offset' => 300]] as $bad) {
            try {
                $this->call('list_messages', $args + $bad);
                $this->fail('Accepted: ' . json_encode($bad));
            } catch (UserError $e) {
                $this->assertStringContainsString('all_folders', $e->getMessage());
            }
        }
    }

    public function testCopyKeepsTheOriginal(): void
    {
        $im = self::$tools->mail()->imap(self::$tools->mail()->account(self::A));
        $im->createFolder('Kopien');
        $uid = $im->append('INBOX', "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: Kopiertest\r\n\r\nx");
        $args = ['account' => self::A, 'target_folder' => 'Kopien', 'copy' => true];
        $r = $this->call('move_messages', $args + ['uid' => $uid]);
        $this->assertSame(1, $r['copied']);
        $this->assertArrayNotHasKey('moved', $r);
        foreach (['INBOX', 'Kopien'] as $folder) {
            $this->assertSame(1, $this->call('list_messages', ['account' => self::A, 'folder' => $folder, 'subject' => 'Kopiertest'])['total_matches'], $folder);
        }
        foreach (['move_messages' => $args, 'delete_messages' => ['account' => self::A]] as $tool => $a) {
            try {
                $this->call($tool, ['uids' => [$uid, 99999]] + ($tool === 'move_messages' ? ['copy' => false] : []) + $a);
                $this->fail($tool . ' accepted an unknown uid');
            } catch (UserError) {
                $this->assertSame([$uid], $im->search('INBOX', ['subject' => 'Kopiertest'])); // nothing happened
            }
        }
        // Subfolders follow a renamed folder.
        $sep = $im->folders()[0]['delimiter'];
        $im->createFolder('Kopien' . $sep . 'Unter');
        $this->call('rename_folder', ['account' => self::A, 'folder' => 'Kopien', 'new_name' => 'Ablage']);
        $names = array_column($im->folders(), 'name');
        $this->assertContains('Ablage' . $sep . 'Unter', $names);
        $this->assertNotContains('Kopien', $names);
    }

    public function testFolderNamesThatExistAreRefused(): void
    {
        $this->call('create_folder', ['account' => self::A, 'folder' => 'Doppelt']);
        $this->call('create_folder', ['account' => self::A, 'folder' => 'Anders']);
        foreach ([['create_folder', ['folder' => 'Doppelt']], ['rename_folder', ['folder' => 'Anders', 'new_name' => 'Doppelt']]] as [$tool, $args]) {
            try {
                $this->call($tool, ['account' => self::A] + $args);
                $this->fail($tool . ' accepted an existing name');
            } catch (UserError $e) {
                $this->assertStringContainsString('exists already', $e->getMessage());
            }
        }
    }

    public function testInvitationRoundTrip(): void
    {
        $event = ['start' => '2027-01-15T14:00', 'end' => '2027-01-15T15:30', 'timezone' => 'Europe/Zurich', 'location' => 'Büro, 2. Stock; links'];
        $d = $this->call('save_draft', ['account' => self::A, 'to' => self::B, 'subject' => 'Kickoff, Teil 1', 'body' => 'Passt das?', 'event' => $event]);
        $sent = $this->call('send_draft', ['account' => self::A, 'uid' => $d['uid']]);
        $this->assertTrue($sent['sent'], json_encode($sent));

        $uid = $this->waitInbox(self::B, 'Kickoff, Teil 1');
        $m = $this->call('read_message', ['account' => self::B, 'uid' => $uid]);
        $this->assertStringContainsString("Passt das?", $m['text']);
        $this->assertStringContainsString('Wann: 2027-01-15 14:00–15:30 (Europe/Zurich)', $m['text']);
        $this->assertStringContainsString('Wo: Büro, 2. Stock; links', $m['text']);
        $this->assertSame(['REQUEST', 'Kickoff, Teil 1', '20270115T130000Z', '20270115T143000Z', 'Büro, 2. Stock; links', self::A],
            [$m['invite']['method'], $m['invite']['summary'], $m['invite']['start'], $m['invite']['end'], $m['invite']['location'], $m['invite']['organizer']]);
        $this->assertSame([self::B], array_column($m['invite']['attendees'], 'email'));
        $this->assertSame(['invite.ics'], array_column($m['attachments'], 'name'));

        $r = $this->call('respond_invite', ['account' => self::B, 'uid' => $uid, 'response' => 'accept', 'send' => true]);
        $this->assertTrue($r['sent'], json_encode($r));
        $answer = $this->call('read_message', ['account' => self::A, 'uid' => $this->waitInbox(self::A, 'Accepted: Kickoff')]);
        $this->assertSame($m['invite']['uid'], $answer['invite']['uid']);
        $this->assertSame('ACCEPTED', $answer['invite']['attendees'][0]['status']);
    }

    public function testInvitationChangeAndCancel(): void
    {
        $this->call('send_message', ['account' => self::A, 'to' => self::B, 'subject' => 'Planung', 'body' => 'Hallo',
            'event' => ['start' => '2027-02-01T09:00', 'end' => '2027-02-01T10:00', 'timezone' => 'Europe/Zurich', 'location' => 'Bern']]);
        $first = $this->call('read_message', ['account' => self::B, 'uid' => $this->waitInbox(self::B, 'Planung')])['invite'];
        $sentUid = $this->call('list_messages', ['account' => self::A, 'folder' => 'Sent', 'subject' => 'Planung'])['messages'][0]['uid'];

        $d = $this->call('update_invite', ['account' => self::A, 'uid' => $sentUid, 'start' => '2027-02-02T11:00', 'end' => '2027-02-02T12:00', 'body' => 'Neuer Termin']);
        $this->assertTrue($d['saved_as_draft']);
        $this->assertSame([self::B], $d['attendees']);
        $this->assertTrue($this->call('send_draft', ['account' => self::A, 'uid' => $d['uid']])['sent']);
        $msg = $this->call('read_message', ['account' => self::B, 'uid' => $this->waitInbox(self::B, 'ndert: Planung')]);
        $new = $msg['invite'];
        $this->assertStringContainsString('Wann: 2027-02-02 11:00–12:00 (Europe/Zurich)', $msg['text']);
        $this->assertSame([$first['uid'], 'REQUEST', 'Planung', '20270202T100000Z', 'Bern'], [$new['uid'], $new['method'], $new['summary'], $new['start'], $new['location']]);
        $this->assertGreaterThan($first['sequence'], $new['sequence']);

        // From the first version again: the number must still go up, or calendars ignore the message.
        sleep(1);
        $r = $this->call('update_invite', ['account' => self::A, 'uid' => $sentUid, 'cancel' => true, 'send' => true]);
        $this->assertTrue($r['sent'], json_encode($r));
        $gone = $this->call('read_message', ['account' => self::B, 'uid' => $this->waitInbox(self::B, 'Abgesagt: Planung')])['invite'];
        $this->assertSame([$first['uid'], 'CANCEL'], [$gone['uid'], $gone['method']]);
        $this->assertGreaterThan($new['sequence'], $gone['sequence']);

        $cancelled = $this->call('list_messages', ['account' => self::A, 'folder' => 'Sent', 'subject' => 'Abgesagt: Planung'])['messages'][0]['uid'];
        foreach ([['uid' => $cancelled, 'location' => 'Thun'], ['uid' => $sentUid], ['uid' => $sentUid, 'cancel' => true, 'location' => 'Thun'],
                  ['uid' => $sentUid, 'start' => '2027-02-02T11:00'], ['uid' => $sentUid, 'start' => '2027-02-02', 'end' => '2027-02-03T10:00']] as $bad) {
            try {
                $this->call('update_invite', ['account' => self::A] + $bad);
                $this->fail('Accepted: ' . json_encode($bad));
            } catch (UserError $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectExceptionMessage('Only invitations sent from this account');
        $inbox = $this->waitInbox(self::B, 'Planung');
        $this->call('update_invite', ['account' => self::B, 'folder' => 'INBOX', 'uid' => $inbox, 'cancel' => true]);
    }

    public function testInviteAcceptLocalizedReply(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:test-" . bin2hex(random_bytes(4)) . "\r\n"
            . "DTSTART:20261215T090000Z\r\nDTEND:20261215T100000Z\r\nSUMMARY:Projektstart\r\nORGANIZER:mailto:" . self::B . "\r\n"
            . "ATTENDEE;CN=Alice;PARTSTAT=NEEDS-ACTION:mailto:" . self::A . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $this->call('send_message', ['account' => self::B, 'to' => self::A, 'subject' => 'Einladung Projektstart', 'body' => 'Bitte zusagen',
            'attachments' => [['filename' => 'invite.ics', 'content_text' => $ics, 'mime_type' => 'text/calendar']]]);
        $uid = $this->waitInbox(self::A, 'Einladung Projektstart');
        $m = $this->call('read_message', ['account' => self::A, 'uid' => $uid]);
        $this->assertSame('Projektstart', $m['invite']['summary']);

        $r = $this->call('respond_invite', ['account' => self::A, 'uid' => $uid, 'response' => 'accept', 'send' => true]);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame('ACCEPTED', $r['response']);
        // alice's language is German.
        $reply = $this->waitInbox(self::B, 'Zugesagt: Projektstart');
        $rm = $this->call('read_message', ['account' => self::B, 'uid' => $reply]);
        $this->assertSame('REPLY', $rm['invite']['method']);
    }

    public function testImageAttachmentIsDownscaled(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('ext-gd missing');
        }
        $img = imagecreatetruecolor(3000, 2000);
        imagefilledrectangle($img, 0, 0, 1500, 2000, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 95);
        $jpeg = (string) ob_get_clean();
        $this->call('send_message', ['account' => self::B, 'to' => self::A, 'subject' => 'Foto', 'body' => 'Bild',
            'attachments' => [['filename' => 'foto.jpg', 'content_base64' => base64_encode($jpeg)]]]);
        $uid = $this->waitInbox(self::A, 'Foto');
        $m = $this->call('read_message', ['account' => self::A, 'uid' => $uid]);
        $r = $this->call('get_attachment', ['account' => self::A, 'uid' => $uid, 'section' => $m['attachments'][0]['section']]);
        $this->assertSame('image/jpeg', $r['image_mime']);
        $this->assertSame(1568, $r['width']);
        $this->assertSame(3000, $r['original_width']);
    }

    public function testPermissionsAndValidation(): void
    {
        $dir = TestEnv::dataDir();
        try {
            $readOnly = self::toolsFor(TestEnv::install($dir, []));
            try {
                $readOnly->call('send_message', ['account' => self::A, 'to' => self::B, 'subject' => 'x', 'body' => 'x']);
                $this->fail('send must be denied');
            } catch (UserError $e) {
                $this->assertStringContainsString('"send" permission', $e->getMessage());
            }
            // Drafts stay allowed without send permission.
            $d = $readOnly->call('save_draft', ['account' => self::A, 'to' => self::B, 'subject' => 'nur Entwurf', 'body' => 'x']);
            $this->assertTrue($d['saved_as_draft']);
            $this->expectException(UserError::class);
            $readOnly->call('list_messages', ['account' => self::A, 'bogus' => 1]);
        } finally {
            putenv('ANY_MAIL_MCP_DATA=' . self::$dataDir);
            TestEnv::rmrf($dir);
        }
    }
}
