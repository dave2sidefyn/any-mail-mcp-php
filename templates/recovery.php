<?php /** @var bool $done @var ?string $error @var string $action @var string $login @var Closure $e */ ?>
<?php if ($done): ?>
  <h1>Installation restored</h1>
  <div class="alert ok">The key is back in place. Settings, people and mailboxes can be read again.</div>
  <div class="row"><a class="button" href="<?= $e($login) ?>">Sign in</a></div>
<?php else: ?>
  <h1>Recovery key needed</h1>
  <p>This installation stores its settings, people and mailboxes encrypted. The key to read them (the file
    <code>secret.key.php</code> in the data folder) is missing or does not match – often after restoring a backup without it.</p>
  <p>If you still have that file, put it back into the data folder. Otherwise enter the <b>recovery key</b> an admin saved
    (52 letters and digits in groups of four, e.g. in a password manager).</p>
  <?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
  <form method="post" action="<?= $e($action) ?>">
    <label for="rk">Recovery key</label>
    <input id="rk" name="recovery_key" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
    <div class="row"><button>Restore</button></div>
  </form>
  <p class="muted">Without the key file or the recovery key the stored data cannot be read by anyone, including us.
    Then the only way forward is a fresh installation: delete the contents of the data folder and set it up again.</p>
<?php endif ?>
