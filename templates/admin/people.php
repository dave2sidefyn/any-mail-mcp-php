<?php
/** @var array<string, array> $users @var string $me @var list<string> $mailboxes @var ?array{name: string, url: string} $invite @var ?string $error
 *  @var bool $allowUserMailboxes @var int $maxMailboxes
 *  @var AnyMailMcp\Admin\Ui $ui @var Closure $e */
$boxes = function (string $prefix, array $selected) use ($mailboxes, $e): string {
    if ($mailboxes === []) {
        return '<p class="muted">You own no mailbox. Owners give access in the settings of their mailbox.</p>';
    }
    $out = '';
    foreach ($mailboxes as $mb) {
        $out .= '<label class="check"><input type="checkbox" name="mailboxes[' . $e($mb) . ']" value="1"' . (in_array($mb, $selected, true) ? ' checked' : '') . '> ' . $e($mb) . '</label>';
    }
    return $out;
};
$roleSelect = fn (string $role) => '<select name="role"><option value="user"' . ($role === 'user' ? ' selected' : '') . '>User – uses the mailboxes below</option>'
    . '<option value="admin"' . ($role === 'admin' ? ' selected' : '') . '>Admin – also manages people and adds mailboxes</option></select>';
?>
<p class="muted">Everyone in your team signs in with their own e-mail and password and connects their own Claude or ChatGPT.
They only see the mailboxes they were given – and they never see mailbox passwords.
Here you can give access to mailboxes you own; owners of other mailboxes do that in the mailbox settings.</p>
<?php if ($error): ?><div class="alert err"><?= $e($error) ?></div><?php endif ?>
<?php if ($invite): ?>
<div class="alert ok"><b>Invitation link for <?= $e($invite['name']) ?></b> – copy it and send it to them (chat, e-mail …). It works once, for 7 days:</div>
<code class="big"><?= $e($invite['url']) ?></code>
<p class="muted">They open it, choose a password and can connect Claude or ChatGPT right away.</p>
<?php endif ?>

<?php foreach ($users as $id => $u): ?>
<details class="client"<?= count($users) === 1 ? ' open' : '' ?>>
  <summary><?= $e($u['name']) ?> <span class="muted">– <?= $e($u['login']) ?> · <?= $u['role'] === 'admin' ? 'Admin' : 'User' ?>
    · <?= count($u['mailboxes']) ?> mailbox<?= count($u['mailboxes']) === 1 ? '' : 'es' ?><?= $u['password_hash'] === null ? ' · invitation open' : '' ?><?= (string) $id === $me ? ' · you' : '' ?></span></summary>
  <form method="post">
    <?= $ui->csrf() ?><input type="hidden" name="id" value="<?= $e($id) ?>">
    <label>Role</label><?= $roleSelect($u['role']) ?>
    <label>Your mailboxes <?= $e($u['name']) ?> can use in Claude / ChatGPT</label>
    <?= $boxes('m', $u['mailboxes']) ?>
    <div class="row">
      <button name="action" value="update">Save</button>
      <button class="secondary" name="action" value="invite"><?= $u['password_hash'] === null ? 'New invitation link' : 'Password reset link' ?></button>
      <?php if ((string) $id !== $me): ?><button class="danger" name="action" value="remove" formnovalidate>Remove</button><?php endif ?>
    </div>
  </form>
</details>
<?php endforeach ?>

<h2>Add a person</h2>
<form method="post">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="create">
  <div class="grid">
    <div><label for="pname">Name</label><input id="pname" name="name" placeholder="Alex Smith" required></div>
    <div><label for="plogin">E-mail (their login)</label><input id="plogin" name="login" type="email" placeholder="alex@your-domain.com" required></div>
  </div>
  <label>Role</label><?= $roleSelect('user') ?>
  <label>Your mailboxes they can use</label>
  <?= $boxes('n', []) ?>
  <div class="row"><button>Add and create invitation link</button></div>
</form>
<p class="muted">No e-mail is sent: you get a link to pass on. Removing a person signs them out of all their apps immediately.</p>

<h2>Own mailboxes</h2>
<form method="post">
  <?= $ui->csrf() ?>
  <input type="hidden" name="action" value="settings">
  <label class="check"><input type="checkbox" name="allow_user_mailboxes" value="1"<?= $allowUserMailboxes ? ' checked' : '' ?>>
    Everyone may add mailboxes of their own</label>
  <p class="hint">They own what they add and decide who else may use it. Admins see that such a mailbox exists, never its content.
    Their mailboxes can only use public mail servers, not addresses in this server's own network.</p>
  <label for="maxmb">Mailboxes per person (not counting admins)</label>
  <input id="maxmb" type="number" min="1" max="100" name="max_mailboxes_per_user" value="<?= (int) $maxMailboxes ?>">
  <div class="row"><button>Save</button></div>
</form>

<h2>Recovery key</h2>
<p>Everything stored here is encrypted with a key in the data folder. Keep its <a href="<?= $e($ui->url('/admin/recovery-key')) ?>">recovery key</a>
  in a password manager: it is the only way back if that key file is lost.</p>
