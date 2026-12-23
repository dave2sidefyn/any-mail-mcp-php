<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Mail\Imap;
use AnyMailMcp\Mail\MailService;
use AnyMailMcp\Mail\Uploads;
use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

/** Mixed charsets (Outlook), named signatures with closing, update_draft, replace_draft_uid and uploads, against GreenMail. */
final class DraftsSignaturesTest extends TestCase
{
    private const A = 'alice@example.test';

    private static string $dataDir;
    private static Config $cfg;
    private static Tools $tools;

    public static function setUpBeforeClass(): void
    {
        if (!TestEnv::available()) {
            return;
        }
        TestEnv::resetMailbox('alice');
        self::$dataDir = TestEnv::dataDir();
        self::$cfg = TestEnv::install(self::$dataDir);
        $accounts = self::$cfg->get('accounts');
        $accounts[self::A]['signature'] = [
            'name' => 'duell',
            'html' => '<p>Alice · Binoxxo Duell – jetzt spielen!</p>',
            'named' => ['geschaeftlich' => ['variants' => [['text' => "Alice Test · Binoxxo Pro\nsidefyn GmbH", 'html' => '<p><b>Alice Test</b> · Binoxxo Pro<br>sidefyn GmbH</p>']]]],
        ];
        self::$cfg->set('accounts', $accounts);
        self::$cfg->save();
        self::$tools = Tools::create(self::$cfg, new Crypto(self::$dataDir), 'https://mail.example.test', null, ['id' => 'u1', 'name' => 'U', 'app' => 'test']);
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

    private function call(string $tool, array $args = []): array
    {
        return self::$tools->call($tool, ['account' => self::A] + $args);
    }

    private function imap(): Imap
    {
        $mail = new MailService(self::$cfg, new Crypto(self::$dataDir));
        return $mail->imap($mail->account(self::A));
    }

    /** @return array{text: string, html: string, attachments: list<array>} */
    private function draft(int $uid): array
    {
        $im = $this->imap();
        return $im->body($im->fetch('Drafts', $uid));
    }

    private function outlookMail(string $subject): int
    {
        $raw = "From: Bob Outlook <bob@example.test>\r\nTo: alice@example.test\r\nSubject: $subject\r\n"
            . "Date: Mon, 14 Dec 2026 10:12:00 +0100\r\nMessage-ID: <outlook-" . bin2hex(random_bytes(4)) . "@example.test>\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"b1\"\r\n\r\n"
            . "--b1\r\nContent-Type: text/plain; charset=\"utf-8\"\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode("Grüsse aus Zürich, schöne Grüße\r\nÄnderung folgt") . "\r\n"
            . "--b1\r\nContent-Type: text/html; charset=\"iso-8859-1\"\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(mb_convert_encoding('<html><head><meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1"></head>'
                . '<body><p>Grüsse aus Zürich, schöne Grüße</p><p>Änderung folgt</p></body></html>', 'ISO-8859-1', 'UTF-8')) . "\r\n"
            . "--b1--\r\n";
        return (int) $this->imap()->append('INBOX', $raw);
    }

    public function testOutlookMailWithMixedCharsetsReadsAndQuotesCorrectly(): void
    {
        $uid = $this->outlookMail('Outlook Umlaute');
        $m = $this->call('read_message', ['uid' => $uid, 'include_html' => true]);
        $this->assertStringContainsString('Grüsse aus Zürich, schöne Grüße', $m['text']);
        $this->assertStringContainsString('Änderung folgt', $m['text']);
        $this->assertStringNotContainsString('Ã', $m['text'] . $m['html']);
        $this->assertStringContainsString('charset=utf-8', $m['html'], 'the HTML says it is UTF-8 now');

        $d = $this->call('reply_message', ['uid' => $uid, 'body' => 'Danke!']);
        $b = $this->draft($d['uid']);
        $this->assertStringContainsString('> Grüsse aus Zürich, schöne Grüße', $b['text']);
        $this->assertStringContainsString('<p>Grüsse aus Zürich, schöne Grüße</p>', $b['html']);
        $this->assertStringNotContainsString('Ã', $b['text'] . $b['html']);
    }

    public function testNamedSignaturesClosingAndOrder(): void
    {
        $l = $this->call('list_signatures');
        $this->assertSame(['duell', 'geschaeftlich'], array_column($l['signatures'], 'name'));
        $this->assertTrue($l['signatures'][0]['default']);
        $this->assertSame('Freundliche Grüsse', $l['signatures'][1]['closing']);
        $this->assertStringContainsString('Binoxxo Pro', $l['signatures'][1]['preview']);

        $d = $this->call('save_draft', ['to' => 'x@example.test', 'subject' => 'Offerte', 'body' => "Guten Tag\n\nAnbei die Offerte.", 'signature' => 'geschaeftlich']);
        $b = $this->draft($d['uid']);
        $this->assertStringContainsString("Anbei die Offerte.\n\nFreundliche Grüsse\n\n-- \nAlice Test · Binoxxo Pro", str_replace("\r\n", "\n", $b['text']));
        $this->assertStringNotContainsString('jetzt spielen', $b['text'] . $b['html']);
        $this->assertStringContainsString('data-signature="geschaeftlich"', $b['html']);

        // A closing in the text: none is added. The default signature is used without a name.
        $d = $this->call('save_draft', ['to' => 'x@example.test', 'subject' => 'Duell', 'body' => "Hoi\n\nLiebe Grüsse\nAlice"]);
        $t = str_replace("\r\n", "\n", $this->draft($d['uid'])['text']);
        $this->assertStringNotContainsString('Freundliche Grüsse', $t);
        $this->assertStringContainsString("Liebe Grüsse\nAlice\n\n-- \nAlice · Binoxxo Duell", $t);

        $d = $this->call('save_draft', ['to' => 'x@example.test', 'subject' => 'Ohne', 'body' => 'Hoi', 'signature' => false]);
        $this->assertSame('Hoi', trim($this->draft($d['uid'])['text']));
        try {
            $this->call('save_draft', ['to' => 'x@example.test', 'subject' => 'X', 'body' => 'Hoi', 'signature' => 'privat']);
            $this->fail('unknown signature accepted');
        } catch (UserError $e) {
            $this->assertStringContainsString('duell, geschaeftlich', $e->getMessage());
        }

        // In a reply: own text, closing, signature, then the quote.
        $uid = $this->outlookMail('Reihenfolge');
        $d = $this->call('reply_message', ['uid' => $uid, 'body' => 'Gerne.', 'signature' => 'geschaeftlich']);
        $t = $this->draft($d['uid'])['text'];
        $pos = array_map(fn ($s) => strpos($t, $s), ['Gerne.', 'Freundliche Grüsse', 'Binoxxo Pro', 'schrieb Bob Outlook', '> Grüsse aus Zürich']);
        $this->assertSame($pos, array_values(array_unique(array_filter($pos, 'is_int'))));
        $this->assertSame($pos, (function (array $p) { sort($p); return $p; })($pos), 'order: text, closing, signature, quote');
    }

    public function testUpdateDraftKeepsWhatIsNotGiven(): void
    {
        $uid = $this->outlookMail('Update Entwurf');
        $d = $this->call('reply_message', ['uid' => $uid, 'body' => 'Erste Fassung.', 'signature' => 'geschaeftlich',
            'attachments' => [['filename' => 'liste.csv', 'content_text' => "a;b\n1;2\n"]]]);

        $u = $this->call('update_draft', ['uid' => $d['uid'], 'body' => 'Zweite Fassung.']);
        $this->assertTrue($u['replaced_draft_removed']);
        $this->assertSame($d['uid'], $u['replaced_uid']);
        $this->assertSame('Re: Update Entwurf', $u['subject']);
        $this->assertSame(['bob@example.test'], $u['to']);
        $this->assertSame(['liste.csv'], array_column($u['attachments'], 'filename'), 'attachments stay');
        $b = $this->draft($u['uid']);
        $t = str_replace("\r\n", "\n", $b['text']);
        $this->assertStringNotContainsString('Erste Fassung', $t . $b['html']);
        $this->assertStringContainsString("Zweite Fassung.\n\nFreundliche Grüsse\n\n-- \nAlice Test · Binoxxo Pro", $t, 'same signature as before');
        $this->assertStringContainsString('> Grüsse aus Zürich', $t, 'quote stays');
        $this->assertSame(1, substr_count($b['html'], '<div class="gmail_quote"'));
        $this->assertSame(1, substr_count($t, 'Freundliche Grüsse'));
        $im = $this->imap();
        $h = \AnyMailMcp\Mail\Mime::parseHeaders($im->rawHeader($im->fetch('Drafts', $u['uid'], false)));
        $this->assertNotEmpty($h['in-reply-to'] ?? null, 'still a reply');
        $this->assertSame([], $im->search('Drafts', ['subject' => 'Update Entwurf', 'body' => 'Erste Fassung']));

        // Only the subject: the text stays exactly; then another signature, text kept.
        $u2 = $this->call('update_draft', ['uid' => $u['uid'], 'subject' => 'Re: Update Entwurf (neu)']);
        $this->assertSame($t, str_replace("\r\n", "\n", $this->draft($u2['uid'])['text']));
        $u3 = $this->call('update_draft', ['uid' => $u2['uid'], 'signature' => 'duell']);
        $t3 = str_replace("\r\n", "\n", $this->draft($u3['uid'])['text']);
        $this->assertStringContainsString("Zweite Fassung.\n\nFreundliche Grüsse\n\n-- \nAlice · Binoxxo Duell", $t3);
        $this->assertStringNotContainsString('Binoxxo Pro', $t3);
        $this->assertStringContainsString('> Grüsse aus Zürich', $t3);

        // New attachments replace the old ones.
        $u4 = $this->call('update_draft', ['uid' => $u3['uid'], 'attachments' => [['filename' => 'neu.txt', 'content_text' => 'neu']]]);
        $this->assertSame(['neu.txt'], array_column($u4['attachments'], 'filename'));
    }

    public function testReplyCanReplaceAnEarlierDraft(): void
    {
        $uid = $this->outlookMail('Ersetzen');
        $first = $this->call('reply_message', ['uid' => $uid, 'body' => 'Version eins']);
        $second = $this->call('reply_message', ['uid' => $uid, 'body' => 'Version zwei', 'replace_draft_uid' => $first['uid']]);
        $this->assertTrue($second['replaced_draft_removed']);
        $im = $this->imap();
        $this->assertSame([$second['uid']], $im->search('Drafts', ['subject' => 'Ersetzen']));
        try {
            $this->call('reply_message', ['uid' => $uid, 'body' => 'x', 'replace_draft_uid' => 999999]);
            $this->fail('unknown draft accepted');
        } catch (UserError $e) {
            $this->assertStringContainsString('999999', $e->getMessage());
        }
        $this->assertSame([$second['uid']], $im->search('Drafts', ['subject' => 'Ersetzen']), 'nothing saved for a wrong uid');
    }

    public function testUploadedFileIsAttached(): void
    {
        $r = $this->call('create_upload_url', ['filename' => 'bericht.pdf']);
        $this->assertMatchesRegularExpression('~^https://mail\.example\.test/upload/up_[0-9a-f]{24}\?t=[0-9a-f]{48}$~', $r['upload_url']);
        parse_str((string) parse_url($r['upload_url'], PHP_URL_QUERY), $q);
        $data = random_bytes(3_000_000);
        $in = fopen('php://memory', 'w+b');
        fwrite($in, $data);
        rewind($in);
        $uploads = new Uploads(self::$dataDir, new Crypto(self::$dataDir));
        $got = $uploads->receive($r['attachment_id'], $q['t'], $in, 'application/pdf');
        $this->assertSame(3_000_000, $got['size_bytes']);
        rewind($in);
        try {
            $uploads->receive($r['attachment_id'], $q['t'], $in, null);
            $this->fail('upload URL used twice');
        } catch (UserError $e) {
            $this->assertStringContainsString('used already', $e->getMessage());
        }
        $this->assertStringNotContainsString(substr($data, 0, 64), (string) file_get_contents(self::$dataDir . '/uploads/' . $r['attachment_id'] . '.bin'), 'stored encrypted');

        $d = $this->call('save_draft', ['to' => 'x@example.test', 'subject' => 'Gross', 'body' => 'Anbei.', 'attachments' => [['attachment_id' => $r['attachment_id']]]]);
        $this->assertSame([['filename' => 'bericht.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 3_000_000]], $d['attachments']);

        // Someone else cannot use the id.
        $other = Tools::create(self::$cfg, new Crypto(self::$dataDir), 'https://mail.example.test', null, ['id' => 'u2', 'name' => 'V', 'app' => 'test']);
        $this->expectException(UserError::class);
        $other->call('save_draft', ['account' => self::A, 'to' => 'x@example.test', 'subject' => 'X', 'body' => 'X', 'attachments' => [['attachment_id' => $r['attachment_id']]]]);
    }
}
