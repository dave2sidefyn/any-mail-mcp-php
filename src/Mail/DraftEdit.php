<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\I18n;
use AnyMailMcp\UserError;
use Throwable;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Message;

/**
 * Reads a stored draft back into its pieces for update_draft: recipients, subject, own text, signature, the quoted or
 * forwarded original below it, attachments. Drafts written by this server mark closing, signature and forwarded part
 * in HTML (amm-closing, amm-signature, amm-forward; quotes use gmail_quote); drafts from mail apps are read as well as possible.
 */
final class DraftEdit
{
    /**
     * @return array{to: list<string>, cc: list<string>, bcc: list<string>, subject: string, in_reply_to: ?string, references: list<string>,
     *   text: string, html: ?string, attachments: list<array>, inline: list<array>, calendar: bool, signature: bool|string}
     */
    public static function parse(string $raw): array
    {
        try {
            $m = Message::from($raw, false);
        } catch (Throwable $e) {
            throw new UserError('The draft cannot be read: ' . mb_substr($e->getMessage(), 0, 120));
        }
        $out = ['to' => [], 'cc' => [], 'bcc' => []];
        foreach (['to', 'cc', 'bcc'] as $k) {
            $h = $m->getHeader($k);
            $out[$k] = $h instanceof AddressHeader ? array_values(array_filter(array_map(fn ($a) => (string) $a->getEmail(), $h->getAddresses()))) : [];
        }
        $h = Mime::parseHeaders((string) strstr($raw, "\n\n", true) ?: (string) strstr($raw, "\r\n\r\n", true));
        $out['subject'] = (string) $m->getSubject();
        $out['in_reply_to'] = Mime::messageIds($h['in-reply-to'] ?? '')[0] ?? null;
        $out['references'] = Mime::messageIds($h['references'] ?? '');
        $out['text'] = str_replace("\r\n", "\n", (string) $m->getTextContent());
        $html = $m->getHtmlContent();
        $out['html'] = $html !== null && $html !== '' ? $html : null;
        $out['attachments'] = [];
        $out['inline'] = [];
        $out['calendar'] = false;
        foreach ($m->getAllParts() as $p) {
            if (strtolower($p->getContentType()) === 'text/calendar') {
                $out['calendar'] = true;
            }
        }
        foreach ($m->getAllAttachmentParts() as $p) {
            $type = strtolower($p->getContentType('application/octet-stream'));
            if ($type === 'text/calendar') {
                continue;
            }
            $data = (string) $p->getBinaryContentStream()?->getContents();
            $cid = trim((string) $p->getContentId(), '<> ');
            if ($cid !== '' && $out['html'] !== null && str_contains($out['html'], 'cid:' . $cid)) {
                $out['inline'][] = ['cid' => $cid, 'name' => Mime::safeFilename((string) ($p->getFilename() ?? 'image')), 'mime' => $type, 'data' => $data];
                continue;
            }
            $name = (string) ($p->getFilename() ?? '');
            $out['attachments'][] = ['name' => Mime::safeFilename($name !== '' ? $name : 'attachment'),
                'mime' => $type . (str_starts_with($type, 'text/') && mb_check_encoding($data, 'UTF-8') ? '; charset=UTF-8' : ''), 'data' => $data];
        }
        $out['signature'] = self::signatureOf($out['text'], $out['html']);
        return $out;
    }

    /** Which signature the draft has: its name when this server added it, true for another one, false for none. */
    private static function signatureOf(string $text, ?string $html): bool|string
    {
        if ($html !== null && preg_match('~<div class="amm-signature" data-signature="([a-z0-9_-]+)"~', $html, $m)) {
            return $m[1];
        }
        [$own] = self::splitText($text);
        return str_contains("\n" . $own . "\n", "\n-- \n") || str_contains($html ?? '', 'class="amm-signature"');
    }

    /**
     * The draft cut into its own part (without closing and signature) and what follows (quote or forwarded message).
     * @param list<string> $closings closings this server may have added
     * @return array{own_text: string, own_html: ?string, tail_text: string, tail_html: string}
     */
    public static function split(string $text, ?string $html, array $closings): array
    {
        [$ownText, $tailText] = self::splitText($text);
        $cut = strpos($ownText, "\n-- \n");
        if (str_starts_with($ownText, "-- \n")) {
            $cut = 0;
        }
        if ($cut !== false) {
            $ownText = substr($ownText, 0, $cut);
        }
        $ownText = self::withoutClosing(rtrim($ownText), $closings);

        $ownHtml = null;
        $tailHtml = '';
        if ($html !== null) {
            $inner = preg_match('~<body[^>]*>(.*)</body>~is', $html, $m) ? $m[1] : $html;
            $tailAt = self::firstOf($inner, ['<div class="gmail_quote"', '<div class="amm-forward"']);
            if ($tailAt !== null) {
                $tailHtml = substr($inner, $tailAt);
                $inner = substr($inner, 0, $tailAt);
            }
            $ownAt = self::firstOf($inner, ['<div class="amm-closing"', '<div class="amm-signature"']);
            if ($ownAt !== null) {
                $inner = substr($inner, 0, $ownAt);
            } elseif ($cut !== false) {
                $inner = null; // a signature from elsewhere that cannot be found in the HTML: rebuild the HTML from the text
            }
            $ownHtml = $inner === null ? null : (preg_replace('~(\s|<br\s*/?>)+$~i', '', $inner) ?? $inner);
        }
        return ['own_text' => $ownText, 'own_html' => $ownHtml, 'tail_text' => $tailText, 'tail_html' => $tailHtml];
    }

    /** @return array{0: string, 1: string} text before the quote or forwarded message, and that part */
    private static function splitText(string $text): array
    {
        $at = null;
        if (preg_match('/\n\n[^\n]*\b(wrote|schrieb)\b[^\n]*:\n\n>/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1];
        }
        foreach (I18n::LANGUAGES as $lang) {
            $pos = strpos($text, "\n\n" . I18n::t($lang, 'quote.header') . "\n");
            if ($pos !== false && ($at === null || $pos < $at)) {
                $at = $pos;
            }
        }
        return $at === null ? [$text, ''] : [substr($text, 0, $at), ltrim(substr($text, $at), "\n")];
    }

    private static function withoutClosing(string $text, array $closings): string
    {
        foreach ($closings as $c) {
            $c = trim((string) $c);
            if ($c !== '' && str_ends_with($text, $c)) {
                return rtrim(substr($text, 0, -strlen($c)));
            }
        }
        return $text;
    }

    private static function firstOf(string $s, array $needles): ?int
    {
        $best = null;
        foreach ($needles as $n) {
            $p = stripos($s, $n);
            if ($p !== false && ($best === null || $p < $best)) {
                $best = $p;
            }
        }
        return $best;
    }
}
