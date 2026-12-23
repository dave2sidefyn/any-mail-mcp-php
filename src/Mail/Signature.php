<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\I18n;
use AnyMailMcp\UserError;

/**
 * Appends a signature of the account to a compose array: directly below the own text, above a quote or forwarded
 * message, with a closing ("Freundliche Grüsse") before it unless the text already ends with one.
 *
 * Account config: signature = [
 *   text, html,                       the default signature, or
 *   variants => [[text, html], ...],  several, one picked at random per message (rotation)
 *   name => 'standard',               name of the default signature
 *   closing => ?string,               closing before it; null = the usual one of the account language, '' = none
 *   named => [name => [variants => [[text, html], ...], closing => ?string]],   more signatures, picked by name
 *   images => [key => file],          logo files in <data>/signature-assets/, referenced in html as "cid:key"
 *   images_mode => link|embed,        link (default): hosted URL, no attachment, no paperclip icon
 * ]                                   embed: inline multipart/related part (shows when images are blocked)
 *
 * In HTML the closing and the signature are marked (class amm-closing / amm-signature), so update_draft finds them again.
 * Tip for crisp logos: store PNGs at 2x the display size and set width/height in the html.
 */
final class Signature
{
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
    public const DEFAULT_NAME = 'standard';

    public function __construct(private readonly string $assetDir, private readonly string $assetBaseUrl)
    {
    }

    /**
     * All signatures of a (normalized) signature config, the default first.
     * @return list<array{name: string, closing: ?string, variants: list<array{text: ?string, html: ?string}>}>
     */
    public static function sets(array $sig): array
    {
        $default = ($sig['variants'] ?? []) !== []
            ? array_map(fn ($v) => ['text' => $v['text'] ?? null, 'html' => $v['html'] ?? null], $sig['variants'])
            : (($sig['text'] ?? null) !== null || ($sig['html'] ?? null) !== null ? [['text' => $sig['text'] ?? null, 'html' => $sig['html'] ?? null]] : []);
        $out = [['name' => (string) ($sig['name'] ?? self::DEFAULT_NAME), 'closing' => $sig['closing'] ?? null, 'variants' => $default]];
        foreach ($sig['named'] ?? [] as $name => $set) {
            $out[] = ['name' => (string) $name, 'closing' => $set['closing'] ?? null,
                'variants' => array_map(fn ($v) => ['text' => $v['text'] ?? null, 'html' => $v['html'] ?? null], $set['variants'] ?? [])];
        }
        return $out;
    }

    /** The signature config fields for a list of signatures (see sets), the first being the default. Images stay as they are. */
    public static function fromSets(array $sig, array $sets): array
    {
        $sets = array_values($sets);
        $first = $sets[0] ?? ['name' => self::DEFAULT_NAME, 'closing' => null, 'variants' => []];
        $list = array_values($first['variants']);
        $named = [];
        foreach (array_slice($sets, 1) as $set) {
            $named[$set['name']] = ['variants' => array_values($set['variants']), 'closing' => $set['closing']];
        }
        return [
            'text' => count($list) === 1 ? $list[0]['text'] : null,
            'html' => count($list) === 1 ? $list[0]['html'] : null,
            'variants' => count($list) > 1 ? $list : [],
            'name' => $first['name'],
            'closing' => $first['closing'],
            'named' => $named,
            'images' => $sig['images'] ?? [],
            'images_mode' => $sig['images_mode'] ?? 'link',
        ];
    }

    /** The closing used before a signature: its own, else the usual one of the language. */
    public static function closing(array $set, string $lang): string
    {
        return $set['closing'] ?? I18n::t($lang, 'signature.closing');
    }

    /** True when the text already ends with a closing like "Freundliche Grüsse", "LG", "Best regards" or "Danke!" (maybe followed by a name). */
    public static function hasClosing(string $text): bool
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text) ?: []), fn ($l) => $l !== '' && $l !== '--'));
        foreach (array_slice($lines, -4) as $line) {
            $l = mb_strtolower(rtrim($line, " \t,.!;:-–"));
            if (mb_strlen($l) > 45) {
                continue;
            }
            if (preg_match('/\b(gr(ü|ue)(ss|ß)\w*|gru(ss|ß)|gruess\w*|regards|salutations|cordialement|saluti|groeten)\b/u', $l)
                || preg_match('/^(lg|mfg|vg|bg|hg|sg|lgs|glg|best|cheers|sincerely|yours( sincerely| truly)?|all the best|best wishes|take care|thanks|many thanks|thank you|thx|tschüss|ciao|bis bald|bis dann|bis später|en schöne|schöne grüsse)$/u', $l)
                || preg_match('/^((vielen|herzlichen|besten|tausend) )?dank(e)?( (dir|euch|ihnen|vielmals|schön))?( (und|&) .*)?$/u', $l)
                || preg_match('/^merci( vielmals| beaucoup)?$/u', $l)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param bool|string|null $which true/null = the default signature, a name = that signature, false = none
     */
    public function apply(array $account, array $compose, bool|string|null $which = true): array
    {
        if ($which === false) {
            return $compose;
        }
        $sig = $account['signature'];
        $sets = self::sets($sig);
        $set = $sets[0];
        if (is_string($which) && strcasecmp($which, $set['name']) !== 0) {
            $found = array_values(array_filter($sets, fn ($s) => strcasecmp($s['name'], $which) === 0));
            if ($found === []) {
                throw new UserError('Unknown signature "' . $which . '" for ' . $account['email'] . '. Available: '
                    . implode(', ', array_column($sets, 'name')) . ' (see list_signatures), or false for none');
            }
            $set = $found[0];
        }
        $variants = $set['variants'];
        if ($variants === []) {
            if (is_string($which) && $which !== $sets[0]['name']) {
                throw new UserError('The signature "' . $set['name'] . '" of ' . $account['email'] . ' is empty');
            }
            return $compose;
        }
        $pick = $variants[random_int(0, count($variants) - 1)];
        $text = $pick['text'] ?? null;
        $html = $pick['html'] ?? null;
        if ($text === null && $html === null) {
            return $compose;
        }
        $text ??= self::plainText((string) $html);
        $body = rtrim((string) ($compose['body'] ?? ''));
        $own = $body !== '' ? $body : Mime::htmlToText((string) ($compose['html'] ?? ''));
        $closing = self::closing($set, (string) ($account['language'] ?? 'en'));
        $closing = $closing !== '' && !self::hasClosing($own) ? $closing : '';
        $marker = htmlspecialchars($set['name'], ENT_QUOTES, 'UTF-8');
        $closingHtml = $closing !== '' ? '<div class="amm-closing">' . nl2br(htmlspecialchars($closing, ENT_QUOTES, 'UTF-8')) . '</div><br>' : '';
        $compose['body'] = ltrim($body . ($closing !== '' ? "\n\n" . $closing : '') . "\n\n-- \n" . $text, "\n");
        $compose['html'] ??= null;
        if ($html === null) {
            if ($compose['html'] !== null) {
                $compose['html'] .= '<br><br>' . $closingHtml . '<div class="amm-signature" data-signature="' . $marker . '">-- <br>'
                    . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>';
            }
            return $compose;
        }
        // An HTML signature turns a plain-text message into text + HTML, so the signature renders.
        $compose['html'] ??= '<div>' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</div>';

        foreach ($sig['images'] as $key => $file) {
            $path = $this->assetPath((string) $file);
            if ($path === null) {
                $html = str_replace('cid:' . $key, '', $html);
                continue;
            }
            if ($sig['images_mode'] === 'embed') {
                $cid = $key . '.' . bin2hex(random_bytes(6)) . '@sig';
                $html = str_replace('cid:' . $key, 'cid:' . $cid, $html);
                $compose['inline'][] = ['cid' => $cid, 'name' => basename($path),
                    'mime' => Mime::guessMime($path), 'data' => (string) file_get_contents($path)];
            } else {
                $html = str_replace('cid:' . $key, htmlspecialchars($this->assetUrl($path), ENT_QUOTES, 'UTF-8'), $html);
            }
        }
        $compose['html'] .= '<br><br>' . $closingHtml . '<div class="amm-signature" data-signature="' . $marker . '">' . $html . '</div>';
        return $compose;
    }

    /** What list_signatures shows: name, default or not, closing, number of variants and a text preview. */
    public static function overview(array $account): array
    {
        $out = [];
        foreach (self::sets($account['signature']) as $i => $set) {
            $first = $set['variants'][0] ?? null;
            $preview = $first === null ? '' : ($first['text'] ?? self::plainText((string) $first['html']));
            $out[] = ['name' => $set['name'], 'default' => $i === 0, 'closing' => self::closing($set, (string) ($account['language'] ?? 'en')),
                'variants' => count($set['variants']), 'preview' => mb_substr($preview, 0, 400)];
        }
        return $out;
    }

    /** Plain-text version of an HTML signature; link addresses are written out unless the label already shows them. */
    public static function plainText(string $html): string
    {
        $html = preg_replace_callback('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>~is', function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $bare = rtrim((string) preg_replace('~^(https?://(www\.)?|mailto:|tel:)~i', '', $url), '/');
            $squash = fn (string $s) => strtolower((string) preg_replace('/[\s\/]+/', '', $s));
            // Image-only links (a linked logo) and labels that already show the address stay as they are.
            if ($url === '' || $url[0] === '#' || $bare === '' || $label === '' || str_contains($squash($label), $squash($bare))) {
                return $m[3];
            }
            return $m[3] . ' (' . htmlspecialchars(str_starts_with($url, 'mailto:') || str_starts_with($url, 'tel:') ? $bare : $url, ENT_QUOTES, 'UTF-8') . ')';
        }, $html) ?? $html;
        return Mime::htmlToText($html);
    }

    public function assetUrl(string $path): string
    {
        return $this->assetBaseUrl . '/signature-assets/' . rawurlencode(basename($path)) . '?v=' . substr(md5_file($path) ?: '0', 0, 8);
    }

    public function assetPath(string $file): ?string
    {
        $name = basename($file);
        if (!preg_match('/^[A-Za-z0-9._-]+\.(png|jpe?g|gif|webp|svg)$/i', $name)) {
            return null;
        }
        $path = $this->assetDir . '/' . $name;
        return is_file($path) ? $path : null;
    }
}
