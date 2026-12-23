<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\Charset;
use AnyMailMcp\Mail\DraftEdit;
use AnyMailMcp\Mail\Signature;
use AnyMailMcp\Mail\Visible;
use PHPUnit\Framework\TestCase;

final class CharsetTest extends TestCase
{
    private const U = 'Grüsse aus Zürich – schöne Grüße';

    public function testEachPartByItsOwnCharset(): void
    {
        $latin1 = mb_convert_encoding('Grüsse aus Zürich', 'ISO-8859-1', 'UTF-8');
        $this->assertSame('Grüsse aus Zürich', Charset::toUtf8($latin1, 'iso-8859-1'));
        $this->assertSame(self::U, Charset::toUtf8(mb_convert_encoding(self::U, 'Windows-1252', 'UTF-8'), 'ISO-8859-1'), 'Latin-1 labels are read as Windows-1252');
        $this->assertSame(self::U, Charset::toUtf8(self::U, 'utf-8'));
        $this->assertSame('Grüsse', Charset::toUtf8(mb_convert_encoding('Grüsse', 'ISO-8859-15', 'UTF-8'), 'iso-8859-15'));
        $this->assertSame('가', Charset::toUtf8("\xb0\xa1", 'ks_c_5601-1987'));
    }

    public function testMissingOrWrongCharsetTriesUtf8First(): void
    {
        $this->assertSame(self::U, Charset::toUtf8(self::U, null));
        $this->assertSame(self::U, Charset::toUtf8(self::U, 'iso-8859-1'), 'UTF-8 labelled Latin-1');
        $this->assertSame(self::U, Charset::toUtf8(mb_convert_encoding(self::U, 'Windows-1252', 'UTF-8'), 'utf-8'), 'Latin-1 labelled UTF-8');
        $this->assertSame(self::U, Charset::toUtf8(mb_convert_encoding(self::U, 'Windows-1252', 'UTF-8'), 'x-no-such-charset'));
        $this->assertSame(self::U, Charset::toUtf8(mb_convert_encoding(self::U, 'UTF-8', 'Windows-1252'), 'utf-8'), 'double-encoded text is repaired');
        $this->assertSame('Smile 😀 Ã¤', Charset::toUtf8('Smile 😀 Ã¤', 'utf-8'), 'one odd pair is left alone');
    }

    public function testHtmlMetaCharsetNoLongerMisleadsTheParser(): void
    {
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1"></head><body><p>' . self::U . '</p></body></html>';
        $this->assertSame(self::U, Visible::fromHtml($html)[0]);
        $this->assertStringContainsString('charset=utf-8"', Charset::htmlMetaUtf8($html));
        $this->assertSame('<meta charset="utf-8">', Charset::htmlMetaUtf8('<meta charset="windows-1252">'));
    }

    public function testBrokenHtmlFallsBackToReadableText(): void
    {
        $broken = '<p>' . mb_convert_encoding(self::U . ' ' . self::U, 'UTF-8', 'Windows-1252') . '</p>';
        $this->assertTrue(Charset::looksBroken(mb_convert_encoding(self::U . self::U, 'UTF-8', 'Windows-1252')));
        $this->assertSame(self::U, Visible::body(self::U, $broken)['text']);
    }

    public function testClosingIsRecognized(): void
    {
        foreach (["Hoi\n\nLiebe Grüsse\nDave", "Danke!", "Text\n\nFreundliche Grüsse", "Text\nMit freundlichen Grüßen\n\nA. Muster", "LG", "Best regards,\nAnna",
                     "Text\n\nBeste Grüsse aus Bern", "Cheers", "Merci vielmals", "Herzliche Grüsse und bis bald", "Danke und Gruss"] as $t) {
            $this->assertTrue(Signature::hasClosing($t), $t);
        }
        foreach (["Hoi\n\nAnbei die Offerte.", "Vielen Dank für Ihre Rückmeldung zur Offerte von letzter Woche, die wir geprüft haben.", "", "Die Grüsse von Anna habe ich ausgerichtet, aber sie wollte noch wissen, wann wir kommen."] as $t) {
            $this->assertFalse(Signature::hasClosing($t), $t);
        }
    }

    public function testDraftIsSplitIntoOwnTextAndQuote(): void
    {
        $text = "Neu.\n\nFreundliche Grüsse\n\n-- \nAlice\n\nAm 14.12.2026 um 10:12 Uhr schrieb Bob <b@x.ch>:\n\n> Alt\n> -- \n> Bob";
        $html = '<html><body><div>Neu.</div><br><br><div class="amm-closing">Freundliche Grüsse</div><br><div class="amm-signature" data-signature="x">Alice</div>'
            . '<br><br><div class="gmail_quote"><blockquote>Alt</blockquote></div></body></html>';
        $p = DraftEdit::split($text, $html, ['Freundliche Grüsse']);
        $this->assertSame('Neu.', $p['own_text']);
        $this->assertSame('<div>Neu.</div>', $p['own_html']);
        $this->assertStringStartsWith('Am 14.12.2026', $p['tail_text']);
        $this->assertStringStartsWith('<div class="gmail_quote">', $p['tail_html']);

        $fwd = DraftEdit::split("Siehe unten.\n\n--- Original message ---\nFrom: x", null, []);
        $this->assertSame('Siehe unten.', $fwd['own_text']);
        $this->assertSame("--- Original message ---\nFrom: x", $fwd['tail_text']);
    }
}
