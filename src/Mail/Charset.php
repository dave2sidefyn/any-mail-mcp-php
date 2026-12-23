<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use Throwable;

/**
 * Turns the text of one MIME part into UTF-8, by the charset of that part.
 *
 * Mail apps often get the charset wrong (Outlook: text/plain in UTF-8 and text/html in ISO-8859-1 in one message,
 * or UTF-8 bytes labelled ISO-8859-1). Missing or wrong labels: UTF-8 first, then Windows-1252 (which also covers Latin-1).
 */
final class Charset
{
    /** Single-byte Western charsets: bytes that are valid multi-byte UTF-8 under such a label are UTF-8 with a wrong label. */
    private const WESTERN = ['iso-8859-1', 'latin1', 'l1', 'iso_8859-1', 'iso8859-1', 'windows-1252', 'cp1252', 'iso-8859-15', 'latin9', 'us-ascii', 'ascii', 'ansi_x3.4-1968'];
    private const ALIASES = ['utf8' => 'utf-8', 'unicode-1-1-utf-8' => 'utf-8', 'ks_c_5601-1987' => 'cp949', 'x-sjis' => 'sjis', 'gb2312' => 'gb18030', 'gbk' => 'gb18030'];
    /** Typical double-encoding: UTF-8 read as Windows-1252 (Ã¤ for ä, â€™ for ’). */
    private const MOJIBAKE = '/Ã[\x{80}-\x{BF}\x{2018}-\x{201E}\x{2020}-\x{2122}\x{0152}\x{0153}\x{0160}\x{0161}\x{0178}\x{017D}\x{017E}\x{0192}\x{02C6}\x{02DC}]|Â[\x{A0}-\x{BF}]|â€/u';

    public static function toUtf8(string $data, ?string $declared): string
    {
        if ($data === '' || !preg_match('/[\x80-\xFF]/', $data)) {
            return $data; // plain ASCII is the same in every charset we meet in mail
        }
        $cs = self::normalize($declared);
        $utf8 = mb_check_encoding($data, 'UTF-8');
        if ($cs === null || $cs === 'utf-8' || ($utf8 && in_array($cs, self::WESTERN, true))) {
            $out = $utf8 ? $data : self::convert($data, 'windows-1252');
        } else {
            $out = self::convert($data, in_array($cs, ['iso-8859-1', 'latin1', 'l1', 'iso_8859-1', 'iso8859-1', 'us-ascii', 'ascii', 'ansi_x3.4-1968'], true) ? 'windows-1252' : $cs)
                ?? ($utf8 ? $data : self::convert($data, 'windows-1252'));
        }
        return self::repair((string) $out);
    }

    /** True when text shows the usual signs of a wrong charset: replacement characters or UTF-8 read as Latin-1. */
    public static function looksBroken(string $text): bool
    {
        return $text !== '' && (str_contains($text, "\u{FFFD}") || preg_match_all(self::MOJIBAKE, $text) >= 2);
    }

    /** After conversion the HTML is UTF-8: its own meta charset must say so, or an HTML parser decodes it a second time. */
    public static function htmlMetaUtf8(string $html): string
    {
        return preg_replace_callback('~<meta\b[^>]*>~i',
            fn (array $m) => preg_replace('~(charset\s*=\s*["\']?)[A-Za-z0-9._:-]+~i', '${1}utf-8', $m[0]) ?? $m[0], $html) ?? $html;
    }

    private static function normalize(?string $cs): ?string
    {
        $cs = strtolower(trim((string) $cs, " \t\"'"));
        if ($cs === '' || in_array($cs, ['unknown-8bit', 'x-unknown', 'unknown', 'default', 'charset', '8bit'], true)) {
            return null;
        }
        return self::ALIASES[$cs] ?? $cs;
    }

    private static function convert(string $data, string $from): ?string
    {
        try {
            $out = mb_convert_encoding($data, 'UTF-8', $from); // throws ValueError for charsets mbstring does not know
            if (is_string($out)) {
                return $out;
            }
        } catch (Throwable) {
        }
        if (function_exists('iconv')) {
            $out = @iconv($from, 'UTF-8//IGNORE', $data);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        return null;
    }

    /** Undoes UTF-8 that was decoded as Windows-1252 once too often, when that clearly makes it better. */
    private static function repair(string $s): string
    {
        if (preg_match_all(self::MOJIBAKE, $s) < 2) {
            return $s;
        }
        try {
            $back = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        } catch (Throwable) {
            return $s;
        }
        // Characters Windows-1252 does not have would turn into "?": then it was not simple double-encoding.
        return is_string($back) && mb_check_encoding($back, 'UTF-8') && substr_count($back, '?') === substr_count($s, '?')
            && preg_match_all(self::MOJIBAKE, $back) === 0 ? $back : $s;
    }
}
