<?php /** @var ?string $key @var ?string $error @var ?array{name: string, at: int} $saved @var AnyMailMcp\Admin\Ui $ui @var Closure $e */ ?>
<h1>Recovery key</h1>
<p>Settings, people, mailbox passwords, approvals and the activity log are stored encrypted. The key sits in its own file,
  <code>secret.key.php</code>, in the data folder. If that file is ever lost – a crashed server, a move, a backup restored without it –
  this recovery key brings everything back. Without either, nobody can read the data any more, including us.</p>
<ul>
  <li>Keep it in a <b>password manager</b> or print it and lock it away – not in a mailbox of this site and not next to the server backups.</li>
  <li>Whoever has the recovery key and a copy of the data folder can read everything. Treat it like the most important password you have.</li>
  <li>The key never changes, so one saved copy is enough.</li>
</ul>
<?php if ($saved !== null): ?><p class="muted">Saved by <?= $e($saved['name']) ?> on <?= $e(date('M j, Y', $saved['at'])) ?>.</p><?php endif ?>
<?php if ($key !== null): ?>
  <pre class="recovery-key"><?= $e($key) ?></pre>
  <form method="post"><?= $ui->csrf() ?>
    <div class="row"><button name="action" value="saved">I have saved it</button></div>
  </form>
<?php else: ?>
  <?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
  <form method="post"><?= $ui->csrf() ?>
    <label for="pw">Your password, to show the key</label>
    <input id="pw" type="password" name="password" autocomplete="current-password" required>
    <div class="row"><button name="action" value="show">Show recovery key</button></div>
  </form>
<?php endif ?>
