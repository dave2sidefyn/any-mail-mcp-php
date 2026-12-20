<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\I18n;
use DateTimeImmutable;
use Throwable;

/** The quoted original below a reply, in the form mail apps recognize and collapse ("On … wrote:", "> ", gmail_quote). */
final class Quote
{
    /**
     * @param array $c compose array (see Mime::build)
     * @param string $date Date header of the original
     * @param string $text plain-text part of the original ('' if none)
     * @param string $html HTML part of the original ('' if none)
     */
    public static function append(array $c, string $lang, string $from, string $date, string $text, string $html): array
    {
        $visible = Visible::body($text, $html)['text']; // quote what the reader saw, not hidden parts
        if ($visible === '' && $html === '') {
            return $c;
        }
        $intro = self::intro($lang, $from, $date);
        $c['body'] = rtrim($c['body']) . "\n\n" . $intro . "\n\n" . self::prefix($visible);
        if ($c['html'] !== null) {
            $c['html'] .= '<br><br><div class="gmail_quote"><div dir="ltr" class="gmail_attr">' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '<br></div>'
                . '<blockquote class="gmail_quote" style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">'
                . ($html !== '' ? self::fragment($html) : nl2br(htmlspecialchars($visible, ENT_QUOTES, 'UTF-8'))) . '</blockquote></div>';
        }
        return $c;
    }

    public static function intro(string $lang, string $from, string $date): string
    {
        try {
            // Without a comment like "(CEST)", in the time zone of the sender.
            $d = trim($date) === '' ? null : new DateTimeImmutable(trim(preg_replace('/\([^)]*\)/', '', $date) ?? $date));
        } catch (Throwable) {
            $d = null;
        }
        return $d === null
            ? sprintf(I18n::t($lang, 'quote.wrote_undated'), $from)
            : sprintf(I18n::t($lang, 'quote.wrote'), $d->format(I18n::t($lang, 'quote.date_format')), $d->format('H:i'), $from);
    }

    /** "> " before every line; lines that are quoted already just go one level deeper. */
    private static function prefix(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', rtrim($text)) ?: [];
        return implode("\n", array_map(fn (string $l) => $l === '' || $l[0] === '>' ? '>' . $l : '> ' . $l, $lines));
    }

    /** Body content only, without inline images: their parts are not in the reply, so they would show as broken. */
    private static function fragment(string $html): string
    {
        $html = preg_replace('~^.*<body[^>]*>|</body>.*$~is', '', $html) ?? '';
        return preg_replace('~<img\b[^>]*\bsrc\s*=\s*["\']?cid:[^>]*>~i', '', $html) ?? $html;
    }
}
