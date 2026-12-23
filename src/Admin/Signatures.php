<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\Mail\Signature;

/**
 * Signature editor for one mailbox. Owners of the mailbox edit the mailbox signatures (text, optional HTML, optional logo):
 * a default one and more with a name (e.g. "geschaeftlich", "duell") that the AI picks with signature: "<name>".
 * Each signature has variants (rotation) and a closing put before it. Everyone who uses the mailbox can set a personal
 * signature that replaces the default one in their own e-mails.
 *
 * The logo is stored in <data>/signature-assets/ and referenced in the HTML as "cid:logo". Replaced logos are kept:
 * e-mails already sent (and signatures copied into mail apps) still link to them.
 */
final class Signatures
{
    /** A line with only this splits pasted HTML into variants (still accepted when saving a variant). */
    public const NEXT = '<!-- next variant -->';
    private const MAX_LOGO_BYTES = 512_000;
    private const MAX_VARIANTS = 30;
    private const LOGO_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    private readonly string $assetDir;
    private readonly Signature $signature;

    public function __construct(private readonly Ui $ui)
    {
        $this->assetDir = $ui->cfg->dataDir . '/signature-assets';
        $this->signature = new Signature($this->assetDir, $ui->base);
    }

    public function handle(): never
    {
        $email = strtolower((string) ($_GET['email'] ?? ''));
        $acc = $this->ui->cfg->accounts()[$email] ?? null;
        $uses = in_array($email, $this->ui->user()['mailboxes'], true);
        $owner = $acc !== null && $this->ui->isOwner($email);
        if ($acc === null || (!$uses && !$owner)) {
            $this->ui->message('Not found', 'Unknown mailbox.', 404);
        }
        $error = null;
        if ($this->ui->isPost()) {
            $action = $this->ui->post('action');
            if ($action === 'personal' && $uses) {
                $this->savePersonal($acc);
            }
            if (!$owner) {
                $error = 'Only an owner of the mailbox can change the mailbox signature.';
            } else {
                $error = match ($action) {
                    'variant_save' => $this->saveVariant($acc),
                    'variant_delete' => $this->deleteVariant($acc),
                    'variant_undo' => $this->undoDelete($acc),
                    'set_create' => $this->createSet($acc),
                    'set_save' => $this->saveSet($acc),
                    'set_default' => $this->makeDefault($acc),
                    'set_delete' => $this->deleteSet($acc),
                    default => $this->saveSettings($acc), // logo and image mode (also the old single form)
                };
            }
        }
        if ($owner && isset($_GET['edit'])) {
            $this->editor($acc, $error);
        }
        $acc = $this->ui->cfg->accounts()[$email];
        $sig = $acc['signature'];
        $logo = $this->logoUrl($sig);
        $personal = $this->ui->user()['signatures'][$email] ?? null;
        $undo = $this->ui->session->get('sig_undo');
        $this->ui->page('Signature – ' . $email, 'signature', [
            'acc' => $acc, 'sig' => $sig, 'error' => $error, 'isAdmin' => $owner, 'uses' => $uses,
            'logoUrl' => $logo,
            'sets' => array_map(fn ($set) => [
                'name' => $set['name'], 'closing' => $set['closing'], 'closingShown' => Signature::closing($set, $acc['language']),
                'variants' => array_map(fn ($v) => ['preview' => $this->preview($v, $sig)] + $v, $set['variants']),
            ], Signature::sets($sig)),
            'undo' => is_array($undo) && ($undo['email'] ?? null) === $email,
            'personal' => $personal,
            'personalPreview' => $personal !== null ? $this->preview(['text' => $personal['text'], 'html' => $personal['html']], $sig) : null,
        ], $error ? 400 : 200);
    }

    /** All variants of one signature (default: the default signature). @return list<array{text: ?string, html: ?string}> */
    public static function variants(array $sig, ?string $set = null): array
    {
        foreach (Signature::sets($sig) as $i => $s) {
            if ($set === null ? $i === 0 : $s['name'] === $set) {
                return $s['variants'];
            }
        }
        return [];
    }

    /** The signature a request is about (?set= or the posted set), or the default one. */
    private function setName(array $acc): string
    {
        $want = (string) ($_POST['set'] ?? $_GET['set'] ?? '');
        $names = array_column(Signature::sets($acc['signature']), 'name');
        return in_array($want, $names, true) ? $want : $names[0];
    }

    private function back(array $acc, ?string $set = null): never
    {
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']) . ($set !== null ? '#sig-' . rawurlencode($set) : ''));
    }

    /** Editor page for one variant (?edit=<index> or ?edit=new, optionally &copy=<index>, &set=<name>). */
    private function editor(array $acc, ?string $error): never
    {
        $sig = $acc['signature'];
        $set = $this->setName($acc);
        $list = self::variants($sig, $set);
        $edit = (string) $_GET['edit'];
        $index = $edit === 'new' ? null : (ctype_digit($edit) && isset($list[(int) $edit]) ? (int) $edit : -1);
        if ($index === -1) {
            $this->back($acc);
        }
        $copy = isset($_GET['copy']) && ctype_digit((string) $_GET['copy']) ? ($list[(int) $_GET['copy']] ?? null) : null;
        $variant = $index !== null ? $list[$index] : ($copy ?? ['text' => null, 'html' => $this->starter($acc)]);
        if ($error !== null) { // keep what was typed
            $variant = ['html' => $this->ui->post('html'), 'text' => $this->ui->post('text')];
        }
        $title = $index !== null ? (count($list) > 1 ? 'Edit variant ' . ($index + 1) : 'Edit signature') : ($copy !== null ? 'New variant (copy)' : 'New variant');
        $sets = Signature::sets($sig);
        $this->ui->page($title . (count($sets) > 1 ? ' („' . $set . '“)' : '') . ' – ' . $acc['email'], 'signature-edit', [
            'acc' => $acc, 'error' => $error, 'index' => $index, 'variant' => $variant,
            'logoUrl' => $this->logoUrl($sig), 'count' => count($list), 'set' => $set,
        ], $error ? 400 : 200);
    }

    /** A first signature to start from: name, mailbox name and logo. */
    private function starter(array $acc): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $name = (string) ($this->ui->user()['name'] ?? '');
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#333333">'
            . '<strong>' . $e($name !== '' ? $name : 'Your name') . '</strong><br>' . $e($acc['name'] ?: $acc['email']) . '<br>'
            . '<a href="mailto:' . $e($acc['email']) . '" style="color:#1a73e8;text-decoration:none">' . $e($acc['email']) . '</a></div>';
        if (isset($acc['signature']['images']['logo'])) {
            $html .= '<div style="margin-top:8px"><img src="cid:logo" alt="" height="40" style="height:40px"></div>';
        }
        return $html;
    }

    /** @return ?string error message, null on success (then redirects) */
    private function saveVariant(array $acc): ?string
    {
        $set = $this->setName($acc);
        $list = self::variants($acc['signature'], $set);
        $i = $this->ui->post('index');
        $index = ctype_digit($i) && isset($list[(int) $i]) ? (int) $i : null;
        $images = $acc['signature']['images'];
        $html = $this->cleanHtml($this->ui->post('html'), $images);
        $text = $this->ui->post('text_mode') === 'custom' ? trim(str_replace("\r\n", "\n", $this->ui->post('text'))) : '';
        if ($html === '' && $text !== '') {
            $html = self::buildHtml($text, isset($images['logo']));
        }
        if (trim(strip_tags($html, '<img>')) === '') {
            return 'The signature is empty.';
        }
        // Pasted HTML with separators becomes several variants.
        $new = array_map(fn ($h) => ['text' => null, 'html' => $h], array_values(array_filter(self::split($html), fn ($h) => $h !== '')));
        $new[0]['text'] = $text !== '' ? $text : null;
        if ($index !== null) {
            array_splice($list, $index, 1, $new);
        } else {
            array_push($list, ...$new);
        }
        if (count($list) > self::MAX_VARIANTS) {
            return 'At most ' . self::MAX_VARIANTS . ' variants.';
        }
        $this->store($acc['email'], $set, $list);
        $this->ui->session->set('sig_undo', null);
        $this->ui->session->flash('ok', count($list) > 1
            ? 'Saved. ' . count($list) . ' variants – one is picked at random for each e-mail.'
            : 'Signature saved. It is added to new e-mails, replies and forwards from ' . $acc['email'] . '.');
        $this->back($acc, $set);
    }

    private function deleteVariant(array $acc): ?string
    {
        $set = $this->setName($acc);
        $list = self::variants($acc['signature'], $set);
        $i = $this->ui->post('index');
        if (!ctype_digit($i) || !isset($list[(int) $i])) {
            return 'This variant does not exist any more.';
        }
        $this->ui->session->set('sig_undo', ['email' => $acc['email'], 'set' => $set, 'index' => (int) $i, 'variant' => $list[(int) $i]]);
        array_splice($list, (int) $i, 1);
        $this->store($acc['email'], $set, $list);
        $this->ui->session->flash('ok', $list === [] ? 'Signature emptied – e-mails that use it have no signature now.' : 'Variant deleted.');
        $this->back($acc, $set);
    }

    private function undoDelete(array $acc): ?string
    {
        $undo = $this->ui->session->get('sig_undo');
        if (!is_array($undo) || ($undo['email'] ?? null) !== $acc['email']) {
            return 'Nothing to undo.';
        }
        $names = array_column(Signature::sets($acc['signature']), 'name');
        $set = in_array($undo['set'] ?? null, $names, true) ? (string) $undo['set'] : $names[0];
        $list = self::variants($acc['signature'], $set);
        array_splice($list, min((int) $undo['index'], count($list)), 0, [$undo['variant']]);
        $this->store($acc['email'], $set, $list);
        $this->ui->session->set('sig_undo', null);
        $this->ui->session->flash('ok', 'Restored.');
        $this->back($acc, $set);
    }

    /** A new, empty signature with a name; then straight to its editor. */
    private function createSet(array $acc): ?string
    {
        $name = Account::signatureName($this->ui->post('name'));
        if ($name === null) {
            return 'Names use lower-case letters, digits, - and _ (e.g. geschaeftlich), at most 40 characters.';
        }
        $sets = Signature::sets($acc['signature']);
        if (in_array($name, array_column($sets, 'name'), true)) {
            return 'A signature "' . $name . '" exists already.';
        }
        if (count($sets) >= 20) {
            return 'At most 20 signatures per mailbox.';
        }
        $sets[] = ['name' => $name, 'closing' => null, 'variants' => []];
        $this->writeSets($acc['email'], $sets);
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']) . '&set=' . rawurlencode($name) . '&edit=new');
    }

    /** Name and closing of one signature. */
    private function saveSet(array $acc): ?string
    {
        $set = $this->setName($acc);
        $name = Account::signatureName($this->ui->post('name'));
        if ($name === null) {
            return 'Names use lower-case letters, digits, - and _ (e.g. geschaeftlich), at most 40 characters.';
        }
        $sets = Signature::sets($acc['signature']);
        if ($name !== $set && in_array($name, array_column($sets, 'name'), true)) {
            return 'A signature "' . $name . '" exists already.';
        }
        $mode = $this->ui->post('closing_mode');
        $closing = match ($mode) {
            'none' => '',
            'custom' => mb_substr(trim(str_replace("\r\n", "\n", $this->ui->post('closing'))), 0, 200),
            default => null,
        };
        if ($mode === 'custom' && $closing === '') {
            return 'Write the closing, or choose "no closing".';
        }
        foreach ($sets as &$s) {
            if ($s['name'] === $set) {
                $s['name'] = $name;
                $s['closing'] = $closing;
            }
        }
        unset($s);
        $this->writeSets($acc['email'], $sets);
        $this->ui->session->flash('ok', 'Saved.' . ($name !== $set ? ' The AI now uses the name "' . $name . '".' : ''));
        $this->back($acc, $name);
    }

    private function makeDefault(array $acc): ?string
    {
        $set = $this->setName($acc);
        $sets = Signature::sets($acc['signature']);
        usort($sets, fn ($a, $b) => ($b['name'] === $set) <=> ($a['name'] === $set));
        $this->writeSets($acc['email'], $sets);
        $this->ui->session->flash('ok', '"' . $set . '" is the default signature now. Personal signatures still replace it.');
        $this->back($acc, $set);
    }

    private function deleteSet(array $acc): ?string
    {
        $set = $this->setName($acc);
        $sets = Signature::sets($acc['signature']);
        if ($sets[0]['name'] === $set) {
            return 'The default signature cannot be deleted: make another one the default first, or delete its variants.';
        }
        $this->writeSets($acc['email'], array_values(array_filter($sets, fn ($s) => $s['name'] !== $set)));
        $this->ui->session->set('sig_undo', null);
        $this->ui->session->flash('ok', 'Signature "' . $set . '" deleted.');
        $this->back($acc);
    }

    /** Writes the variants of one signature back: one variant as plain text/html, several as a rotation. */
    private function store(string $email, string $set, array $list): void
    {
        $all = $this->ui->cfg->get('accounts', []);
        $raw = is_array($all[$email] ?? null) ? $all[$email] : [];
        $sets = Signature::sets(Account::normalize($raw + ['email' => $email])['signature']);
        foreach ($sets as &$s) {
            if ($s['name'] === $set) {
                $s['variants'] = array_values($list);
            }
        }
        unset($s);
        $this->writeSets($email, $sets);
    }

    /** @param list<array{name: string, closing: ?string, variants: list}> $sets the default first */
    private function writeSets(string $email, array $sets): void
    {
        $all = $this->ui->cfg->get('accounts', []);
        $raw = is_array($all[$email] ?? null) ? $all[$email] : [];
        $old = Account::normalize($raw + ['email' => $email])['signature'];
        $raw['signature'] = Signature::fromSets($old, $sets);
        $all[$email] = $raw;
        $this->ui->cfg->set('accounts', $all);
        $this->ui->cfg->save();
    }

    /**
     * Turns what the visual editor sends back into e-mail HTML: logo URLs become cid:logo again,
     * scripts and event handlers are dropped.
     */
    private function cleanHtml(string $html, array $images): string
    {
        $html = trim(str_replace("\r\n", "\n", $html));
        foreach ($images as $key => $file) {
            $html = preg_replace('~(?:https?:)?//[^"\'\s>]*/signature-assets/' . preg_quote(rawurlencode(basename((string) $file)), '~') . '(?:\?v=[0-9a-f]+)?~', 'cid:' . $key, $html) ?? $html;
        }
        $html = preg_replace('~<(script|style|iframe|object|embed|form)\b.*?(</\1>|$)~is', '', $html) ?? $html;
        $html = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html) ?? $html;
        return preg_replace('~(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2~i', '$1=$2#$2', $html) ?? $html;
    }

    /** The signed-in person's own signature for this mailbox; empty fields go back to the mailbox signature. */
    private function savePersonal(array $acc): never
    {
        $text = trim(str_replace("\r\n", "\n", $this->ui->post('text')));
        $html = trim($this->ui->post('html'));
        if ($html === '' && $text !== '' && $this->ui->post('with_logo') !== '' && isset($acc['signature']['images']['logo'])) {
            $html = self::buildHtml($text, true);
        }
        $this->ui->users->setSignature($this->ui->userId(), $acc['email'], $text !== '' ? $text : null, $html !== '' ? $html : null);
        $this->ui->session->flash('ok', $text === '' && $html === ''
            ? 'Personal signature removed – your e-mails use the mailbox signature again.'
            : 'Your personal signature is saved. It is used in e-mails you write from ' . $acc['email'] . ' with Claude or ChatGPT.');
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']));
    }

    private static function buildHtml(string $text, bool $logo): string
    {
        return '<div>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div>'
            . ($logo ? '<div style="margin-top:8px"><img src="cid:logo" alt="" height="40" style="height:40px"></div>' : '');
    }

    /** Logo upload/removal and link-or-embed. Also accepts the old one-form post (text + html + logo). @return ?string error */
    private function saveSettings(array $acc): ?string
    {
        $all = $this->ui->cfg->get('accounts', []);
        $raw = is_array($all[$acc['email']] ?? null) ? $all[$acc['email']] : [];
        $old = Account::normalize($raw + ['email' => $acc['email']])['signature'];
        $images = $old['images'];
        $upload = $_FILES['logo'] ?? null;
        $added = false;
        if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$stored, $problem] = $this->storeLogo($upload, $acc['email']);
            if ($stored === null) {
                return $problem;
            }
            $added = !isset($images['logo']);
            $images['logo'] = $stored;
        }
        $sets = Signature::sets($old);
        if ($this->ui->post('remove_logo') !== '') {
            unset($images['logo']);
            foreach ($sets as &$s) {
                $s['variants'] = array_map(fn ($v) => ['text' => $v['text'], 'html' => $v['html'] === null ? null
                    : (preg_replace('~<img\b[^>]*cid:logo[^>]*>~i', '', $v['html']) ?? $v['html'])], $s['variants']);
            }
            unset($s);
        }
        $list = $sets[0]['variants'];
        $text = trim(str_replace("\r\n", "\n", $this->ui->post('text')));
        $created = $list === [] && $text !== '';
        if ($created) { // old single form, or first save with text
            $html = trim($this->ui->post('html'));
            $sets[0]['variants'] = [['text' => $text, 'html' => $html !== '' ? $html : (isset($images['logo']) ? self::buildHtml($text, true) : null)]];
        }
        $raw['signature'] = Signature::fromSets(['images' => $images, 'images_mode' => $this->ui->post('images_mode') === 'embed' ? 'embed' : 'link'], $sets);
        $all[$acc['email']] = $raw;
        $this->ui->cfg->set('accounts', $all);
        $this->ui->cfg->save();
        $this->ui->session->flash('ok', match (true) {
            $created => 'Signature saved.',
            $added && array_merge(...array_column($sets, 'variants')) !== [] => 'Logo saved. Add it to a signature with the "Logo" button in the editor.',
            default => 'Saved.',
        });
        $this->ui->redirect('/admin/signature?email=' . rawurlencode($acc['email']));
    }

    /** @return list<string> the parts of a field split at lines with only self::NEXT (one part without it) */
    public static function split(string $value): array
    {
        $value = str_replace("\r\n", "\n", $value);
        $parts = preg_split('/^[ \t]*' . preg_quote(self::NEXT, '/') . '[ \t]*$/m', $value) ?: [$value];
        return array_map('trim', $parts);
    }

    private function logoUrl(array $sig): ?string
    {
        $logo = isset($sig['images']['logo']) ? $this->signature->assetPath($sig['images']['logo']) : null;
        return $logo !== null ? $this->signature->assetUrl($logo) : null;
    }

    /** @return array{0: ?string, 1: ?string} stored file name, or null and an error text */
    private function storeLogo(array $f, string $email): array
    {
        $fail = fn (string $m) => [null, $m];
        if (($f['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            return $fail('The upload failed. Please try again.');
        }
        if ((int) $f['size'] > self::MAX_LOGO_BYTES) {
            return $fail('The logo is too large (max 500 KB). Use a PNG about twice the size it is shown at, e.g. 300 × 80 px.');
        }
        $info = @getimagesize((string) $f['tmp_name']);
        $ext = $info !== false ? (self::LOGO_TYPES[$info[2]] ?? null) : null;
        if ($ext === null) {
            return $fail('Please upload a PNG, JPEG, GIF or WebP image.');
        }
        if (!is_dir($this->assetDir) && !@mkdir($this->assetDir, 0700, true)) {
            return $fail('Cannot create the folder for signature images.');
        }
        $name = preg_replace('/[^a-z0-9]+/', '-', strtolower($email)) . '-logo-' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file((string) $f['tmp_name'], $this->assetDir . '/' . $name)) {
            return $fail('Cannot store the logo.');
        }
        @chmod($this->assetDir . '/' . $name, 0600);
        return [$name, null];
    }

    /** HTML preview with images pointing to their public URLs. CSP blocks scripts, so the admin's own HTML is safe to show. */
    private function preview(array $variant, array $sig): ?string
    {
        $html = $variant['html'] ?? null;
        if ($html === null) {
            return $variant['text'] !== null ? nl2br(htmlspecialchars($variant['text'], ENT_QUOTES, 'UTF-8')) : null;
        }
        foreach ($sig['images'] as $key => $file) {
            $path = $this->signature->assetPath((string) $file);
            $html = str_replace('cid:' . $key, $path !== null ? htmlspecialchars($this->signature->assetUrl($path), ENT_QUOTES, 'UTF-8') : '', $html);
        }
        return $html;
    }
}
