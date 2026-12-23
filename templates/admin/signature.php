<?php
/** @var array $acc @var array $sig @var ?string $error @var ?string $logoUrl
 *  @var list<array{name: string, closing: ?string, closingShown: string, variants: list<array{text: ?string, html: ?string, preview: ?string}>}> $sets
 *  @var bool $undo
 *  @var bool $isAdmin (owner of the mailbox) @var bool $uses @var ?array $personal @var ?string $personalPreview
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$q = '?email=' . rawurlencode($acc['email']);
?>
<?php if ($isAdmin): ?>
<div class="mb-links tabs">
  <a href="<?= $e($ui->url('/admin/account' . $q)) ?>">Settings</a>
  <b>Signature</b>
  <a href="<?= $e($ui->url('/admin/activity?account=' . rawurlencode($acc['email']))) ?>">Activity</a>
</div>
<?php endif ?>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>

<?php if ($uses): ?>
<h2>Your personal signature</h2>
<p class="muted">Used in e-mails <b>you</b> write from <?= $e($acc['email']) ?> with Claude or ChatGPT, instead of the default mailbox signature. Leave it empty to use the mailbox signatures below.</p>
<?php if ($personalPreview !== null): ?><div class="sig-preview">-- <br><?= $personalPreview ?></div><?php endif ?>
<form method="post">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="personal">
  <textarea name="text" rows="4" aria-label="Personal signature text" placeholder="<?= $e($ui->user()['name']) ?>&#10;<?= $e($acc['name'] ?: 'Team') ?>"><?= $e($personal['text'] ?? '') ?></textarea>
  <?php if ($logoUrl !== null): ?>
  <label class="check"><input type="checkbox" name="with_logo" value="1"<?= $personal === null || str_contains((string) ($personal['html'] ?? ''), 'cid:logo') ? ' checked' : '' ?>> Add the mailbox logo below my text</label>
  <?php endif ?>
  <details>
    <summary>Own HTML (advanced)</summary>
    <textarea name="html" rows="6" aria-label="Personal HTML signature"><?= $e($personal['html'] ?? '') ?></textarea>
    <p class="hint">Leave empty to build it from your text. <code>cid:logo</code> shows the mailbox logo.</p>
  </details>
  <div class="row"><button>Save my signature</button></div>
</form>
<?php endif ?>

<h2>Mailbox signatures</h2>
<p class="muted">Used for everyone without a personal signature<?= $isAdmin ? '' : ' – only an owner of the mailbox can change them' ?>.
  The AI uses the <b>default</b> one unless it is asked for another by name (e.g. “answer with the signature geschaeftlich”).
  The signature goes directly below the text, above the quoted e-mail; the closing goes before it unless the text ends with one already.</p>

<?php if ($undo && $isAdmin): ?>
<form method="post" class="alert ok undo-bar"><?= $ui->csrf() ?><input type="hidden" name="action" value="variant_undo">
  <span>Deleted.</span> <button class="secondary small">Undo</button></form>
<?php endif ?>

<?php foreach ($sets as $n => $set): $variants = $set['variants']; $sq = $q . '&set=' . rawurlencode($set['name']); ?>
<section class="sig-set" id="sig-<?= $e($set['name']) ?>">
<h3><?= $e($set['name']) ?><?= $n === 0 ? ' <span class="muted">· default</span>' : '' ?></h3>
<p class="muted">Closing: <?= $set['closingShown'] !== '' ? '„' . $e($set['closingShown']) . '“' . ($set['closing'] === null ? ' (usual one for ' . $e($acc['language'] === 'de' ? 'German' : 'English') . ')' : '') : 'none' ?>
  <?php if (count($variants) > 1): ?>· <b><?= count($variants) ?> variants</b> – one is picked at random for each e-mail.<?php endif ?></p>

<?php if ($variants === []): ?>
  <div class="info">No text yet<?= $isAdmin ? '' : '.' ?><?php if ($isAdmin): ?> – <a href="<?= $e($ui->url('/admin/signature' . $sq . '&edit=new')) ?>">write it</a>.<?php endif ?></div>
<?php endif ?>

<?php foreach ($variants as $i => $v): ?>
<div class="variant">
  <div class="variant-head">
    <span class="muted"><?= count($variants) > 1 ? 'Variant ' . ($i + 1) : 'Signature' ?><?= $v['text'] !== null ? ' · own plain-text version' : '' ?></span>
    <span class="variant-actions">
      <button type="button" class="secondary small sig-copy" hidden title="Copy this signature to paste it into Apple Mail, Outlook or Gmail">Copy</button>
    <?php if ($isAdmin): ?>
      <a class="button secondary small" href="<?= $e($ui->url('/admin/signature' . $sq . '&edit=' . $i)) ?>">Edit</a>
      <a class="button secondary small" href="<?= $e($ui->url('/admin/signature' . $sq . '&edit=new&copy=' . $i)) ?>" title="New variant based on this one">Duplicate</a>
      <form method="post"><?= $ui->csrf() ?><input type="hidden" name="action" value="variant_delete"><input type="hidden" name="set" value="<?= $e($set['name']) ?>"><input type="hidden" name="index" value="<?= $i ?>">
        <button class="secondary small danger-text">Delete</button></form>
    <?php endif ?>
    </span>
  </div>
  <div class="sig-preview"><?php if ($set['closingShown'] !== ''): ?><div class="muted"><?= nl2br($e($set['closingShown'])) ?></div><br><?php endif ?>-- <br><div class="sig-body"><?= $v['preview'] ?></div></div>
</div>
<?php endforeach ?>

<?php if ($isAdmin): ?>
<?php if ($variants !== []): ?>
<p><a class="button secondary small" href="<?= $e($ui->url('/admin/signature' . $sq . '&edit=new')) ?>">+ Add variant</a>
  <span class="hint">Several variants rotate – e.g. a different project or offer in each e-mail.</span></p>
<?php endif ?>
<details>
  <summary>Name and closing<?= $n === 0 ? '' : ', default, delete' ?></summary>
  <form method="post">
    <?= $ui->csrf() ?><input type="hidden" name="action" value="set_save"><input type="hidden" name="set" value="<?= $e($set['name']) ?>">
    <label for="name-<?= $n ?>">Name <span class="muted">(the AI asks for it like this; lower-case letters, digits, - and _)</span></label>
    <input id="name-<?= $n ?>" name="name" value="<?= $e($set['name']) ?>" pattern="[a-z0-9][a-z0-9_\-]{0,39}" required>
    <label class="check"><input type="radio" name="closing_mode" value="auto"<?= $set['closing'] === null ? ' checked' : '' ?>> Usual closing (<?= $e(\AnyMailMcp\I18n::t($acc['language'], 'signature.closing')) ?>)</label>
    <label class="check"><input type="radio" name="closing_mode" value="custom"<?= $set['closing'] !== null && $set['closing'] !== '' ? ' checked' : '' ?>> Own closing:
      <input name="closing" value="<?= $e($set['closing'] ?? '') ?>" aria-label="Own closing" placeholder="Liebe Grüsse"></label>
    <label class="check"><input type="radio" name="closing_mode" value="none"<?= $set['closing'] === '' ? ' checked' : '' ?>> No closing</label>
    <div class="row"><button class="secondary">Save</button></div>
  </form>
  <?php if ($n > 0): ?>
  <div class="row">
    <form method="post"><?= $ui->csrf() ?><input type="hidden" name="action" value="set_default"><input type="hidden" name="set" value="<?= $e($set['name']) ?>"><button class="secondary small">Make default</button></form>
    <form method="post"><?= $ui->csrf() ?><input type="hidden" name="action" value="set_delete"><input type="hidden" name="set" value="<?= $e($set['name']) ?>"><button class="secondary small danger-text">Delete signature</button></form>
  </div>
  <?php endif ?>
</details>
<?php endif ?>
</section>
<?php endforeach ?>

<?php if (array_merge(...array_column($sets, 'variants')) !== []): ?>
<p class="hint">Use the same signature in your mail app: <b>Copy</b>, then paste it in Apple Mail (Settings → Signatures), Outlook or Gmail. The logo stays on this server.</p>
<script src="<?= $e($ui->url('/assets/sig-copy.js')) ?>" defer></script>
<?php endif ?>
<?php if ($isAdmin): ?>
<form method="post" class="row" style="align-items:flex-end">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="set_create">
  <div><label for="new-set">New signature with a name</label>
    <input id="new-set" name="name" placeholder="geschaeftlich" pattern="[a-z0-9][a-z0-9_\-]{0,39}" required></div>
  <button class="secondary">+ Add signature</button>
</form>

<h2>Logo</h2>
<form method="post" enctype="multipart/form-data">
  <?= $ui->csrf() ?><input type="hidden" name="action" value="settings">
  <?php if ($logoUrl !== null): ?>
  <div class="row" style="margin-top:0;align-items:center"><img src="<?= $e($logoUrl) ?>" alt="current logo" style="max-height:40px;max-width:200px"><label class="check" style="margin:0"><input type="checkbox" name="remove_logo" value="1"> Remove logo (also from the signatures)</label></div>
  <label for="logo">Replace logo</label>
  <?php else: ?>
  <label for="logo">Logo <span class="muted">(optional – PNG, JPEG, GIF or WebP, max 500 KB)</span></label>
  <?php endif ?>
  <input id="logo" type="file" name="logo" accept="image/png,image/jpeg,image/gif,image/webp">
  <p class="hint">Upload it at twice the display size (e.g. 300 × 80 px for 150 × 40) so it is sharp. In the editor, the <b>Logo</b> button inserts it.</p>
  <label class="check"><input type="radio" name="images_mode" value="link"<?= $sig['images_mode'] === 'link' ? ' checked' : '' ?>> Link the logo (recommended – no paperclip icon; some mail apps ask before showing images)</label>
  <label class="check"><input type="radio" name="images_mode" value="embed"<?= $sig['images_mode'] === 'embed' ? ' checked' : '' ?>> Embed the logo in every e-mail (always visible, shows as attachment in some apps)</label>
  <div class="row"><button>Save logo settings</button><a class="button secondary" href="<?= $e($ui->url('/admin')) ?>">Back</a></div>
</form>
<?php endif ?>
