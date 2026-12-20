<?php /** @var bool $enabled @var array $state @var ?array $new see UpdateCheck::parse @var ?string $problem @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
// Release notes are Markdown; headings and lists are enough here.
$notes = function (string $md) use ($e): string {
    $out = '';
    $list = false;
    foreach (preg_split('/\R/', $md) ?: [] as $line) {
        $line = trim(preg_replace(['/\[([^\]]+)\]\([^)]*\)/', '/\*\*|`/'], ['$1', ''], $line) ?? '');
        $item = preg_match('/^[-*] (.+)$/', $line, $m) === 1;
        if ($list !== $item) {
            $out .= $item ? '<ul>' : '</ul>';
            $list = $item;
        }
        $out .= $item ? '<li>' . $e($m[1]) . '</li>' : (preg_match('/^#+ (.+)$/', $line, $h) ? '<p><b>' . $e($h[1]) . '</b></p>' : ($line === '' ? '' : '<p>' . $e($line) . '</p>'));
    }
    return $out . ($list ? '</ul>' : '');
};
?>
<p>Installed: <b><?= $e(\AnyMailMcp\McpServer::VERSION) ?></b><?php if ($new !== null): ?> · Available: <b><?= $e($new['version']) ?></b><?= $new['date'] !== null ? ' <span class="muted">(' . $e($new['date']) . ')</span>' : '' ?><?php endif ?></p>
<?php if ($new !== null): ?>
<div class="info">
  <?= ($new['notes'] ?? '') !== '' ? $notes($new['notes']) : '' ?>
  <p><a href="<?= $e($new['url']) ?>" target="_blank" rel="noopener">Release on GitHub</a></p>
</div>
<?php if ($problem !== null): ?>
<div class="alert warn"><b>This server cannot update by itself.</b> <?= $e($problem) ?> Or <a href="<?= $e($ui->url('/help#manual-update')) ?>">update by hand</a>.</div>
<?php else: ?>
<form method="post"><?= $ui->csrf() ?><input type="hidden" name="version" value="<?= $e($new['version']) ?>">
  <div class="row"><button name="action" value="install">Update to v<?= $e($new['version']) ?></button></div>
</form>
<p class="muted">Takes up to a minute; leave this page open. The site pauses for a few seconds while the files are replaced. Mailboxes, people, settings and connected apps stay.
  Changes you made to the app's own files are replaced. If the new version does not start, the previous one is put back.</p>
<?php endif ?>
<?php elseif (!$enabled): ?><p>Checking for new versions is off.</p>
<?php elseif ($state['checked'] > 0): ?><p><?= $state['error'] !== null ? 'The last check failed (' . $e($state['error']) . ').' : 'You have the latest version.' ?></p>
<?php endif ?>
<form method="post" class="inline-actions"><?= $ui->csrf() ?>
  <?php if ($enabled): ?><button class="secondary small" name="action" value="check">Check now</button>
  <button class="secondary small" name="action" value="off">Stop checking</button>
  <?php else: ?><button class="secondary small" name="action" value="on">Check for new versions</button><?php endif ?>
</form>
<p class="muted small"><?php if ($state['checked'] > 0): ?>Last check: <?= $e(date('Y-m-d H:i', $state['checked'])) ?>. <?php endif ?>The check asks GitHub once a day for the latest release,
  only while an admin uses the admin area. Nothing about this installation is sent.</p>
