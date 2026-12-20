<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\Quote;
use PHPUnit\Framework\TestCase;

final class QuoteTest extends TestCase
{
    private const DATE = 'Mon, 14 Dec 2026 10:12:00 +0100 (CET)';

    public function testIntroPerLanguage(): void
    {
        $this->assertSame('On 14 Dec 2026 at 10:12, Anna <a@x.ch> wrote:', Quote::intro('en', 'Anna <a@x.ch>', self::DATE));
        $this->assertSame('Am 14.12.2026 um 10:12 Uhr schrieb Anna <a@x.ch>:', Quote::intro('de', 'Anna <a@x.ch>', self::DATE));
        $this->assertSame('a@x.ch schrieb:', Quote::intro('de', 'a@x.ch', 'not a date'));
        $this->assertSame('a@x.ch wrote:', Quote::intro('en', 'a@x.ch', ''));
    }

    public function testPlainTextIsPrefixedAndNested(): void
    {
        $c = Quote::append(['body' => "Danke\n", 'html' => null], 'de', 'a@x.ch', self::DATE, "Hallo\r\n\r\n> alt\r\n", '');
        $this->assertSame("Danke\n\nAm 14.12.2026 um 10:12 Uhr schrieb a@x.ch:\n\n> Hallo\n>\n>> alt", $c['body']);
        $this->assertNull($c['html']);
    }

    public function testHtmlQuoteIsMarkedForMailApps(): void
    {
        $c = Quote::append(['body' => 'Hi', 'html' => '<p>Hi</p>'], 'en', 'Anna <a@x.ch>', self::DATE, '',
            '<html><head><title>T</title></head><body class="x"><p>Hello</p><img width="1" src="cid:logo"><img src="https://x.ch/a.png"></body></html>');
        $this->assertStringStartsWith('<p>Hi</p><br><br><div class="gmail_quote">', $c['html']);
        $this->assertStringContainsString('Anna &lt;a@x.ch&gt; wrote:', $c['html']);
        $this->assertStringContainsString('<p>Hello</p><img src="https://x.ch/a.png"></blockquote></div>', $c['html']);
        $this->assertStringNotContainsString('<title>', $c['html']);
        $this->assertStringContainsString('> Hello', $c['body']);
    }

    public function testEmptyOriginalIsNotQuoted(): void
    {
        $c = ['body' => 'Hi', 'html' => null];
        $this->assertSame($c, Quote::append($c, 'en', 'a@x.ch', self::DATE, '', ''));
    }
}
