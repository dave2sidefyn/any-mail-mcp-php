<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Account;
use AnyMailMcp\ActivityLog;
use AnyMailMcp\MailboxStatus;
use AnyMailMcp\NetGuard;
use AnyMailMcp\RateLimit;
use AnyMailMcp\Users;
use AnyMailMcp\Crypto;
use AnyMailMcp\I18n;
use AnyMailMcp\Mail\Imap;
use AnyMailMcp\Mail\Smtp;
use AnyMailMcp\Setup\Autodetect;
use AnyMailMcp\Setup\ProviderHints;
use Throwable;

/**
 * Add, edit, test and remove mailboxes. Only the owners of a mailbox open its settings – being admin is not enough.
 * Admins add mailboxes, and everyone else too when the installation allows it (see Ui::addMailboxProblem); whoever adds
 * one owns it. Mailboxes saved by someone who is not an admin may only use public servers (Account public_only).
 * Whoever adds an address that exists already and proves its password becomes a co-owner; an admin may remove
 * a mailbox nobody owns any more.
 *
 * Adding is two steps: address + password → autodetected settings to review → "Test and save".
 * The form in progress (with the password, encrypted) is kept in the admin session, never in
 * hidden form fields, so passwords are typed once and never sent back to the browser.
 */
final class Accounts
{
    private const DRAFT = 'account_draft';
    /** Adding attempts (autodetection, password checks of existing mailboxes) per person who is not an admin. */
    private const ADD_ATTEMPTS = 10;
    private const ADD_WINDOW = 3600;
    /** Look-ups of a person by login when sharing, per person who is not an admin (each one tells whether a login exists). */
    private const SHARE_LOOKUPS = 30;

    /** @var array{0: ?string, 1: ?string}|null the person typed under "Share with", once looked up: [id, error] */
    private ?array $newPerson = null;

    private readonly Crypto $crypto;

    public function __construct(private readonly Ui $ui)
    {
        $this->crypto = new Crypto($ui->cfg->dataDir);
    }

    public function handle(): never
    {
        $action = $this->ui->isPost() ? $this->ui->post('action') : '';
        if (!isset($_GET['email'])) {
            if (($problem = $this->ui->addMailboxProblem()) !== null) {
                $this->ui->message('Add mailbox', $problem, 403);
            }
            match ($action) {
                'detect' => $this->detect(),
                'save' => $this->save(null),
                default => $this->start(),
            };
        }
        $email = strtolower((string) $_GET['email']);
        $stored = $this->ui->cfg->accounts()[$email] ?? null;
        if ($stored === null) {
            $this->ui->message('Not found', 'Unknown mailbox.', 404);
        }
        if (!$this->ui->isOwner($email)) {
            if ($action === 'remove' && $this->ui->isAdmin() && $stored['owners'] === [] && $this->ui->users->heldOwnersOf($email) === []) {
                $this->remove($email);
            }
            $this->ui->message('Owners only', 'Only the owners of ' . $email . ' can open its settings. '
                . 'Ask one of them – or, if you know the mailbox password, add it again under "Add mailbox" to become an owner.', 403);
        }
        match ($action) {
            'save' => $this->save($stored),
            'test' => $this->test($stored),
            'remove' => $this->remove($email),
            default => $this->edit($stored),
        };
    }

    // ------------------------------------------------------------------ steps

    private function start(?string $error = null): never
    {
        $this->ui->session->set(self::DRAFT, null);
        $this->ui->page('Add mailbox', 'account-start', [
            'error' => $error, 'email' => $this->ui->post('email'), 'name' => $this->ui->post('name'),
            'language' => $this->ui->post('language') ?: 'en', 'languages' => I18n::LANGUAGES,
            'first' => $this->ui->cfg->accounts() === [], 'hints' => ProviderHints::all(),
        ], $error ? 400 : 200);
    }

    private function detect(): never
    {
        $email = strtolower(trim($this->ui->post('email')));
        $password = $this->ui->post('password');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $this->start('Please enter the e-mail address and its password.');
        }
        if (!$this->ui->isAdmin() && !(new RateLimit($this->ui->cfg->dataDir))->hit('add:' . $this->ui->userId(), self::ADD_ATTEMPTS, self::ADD_WINDOW)) {
            $this->start('Too many attempts. Please try again in an hour.');
        }
        if (($existing = $this->ui->cfg->accounts()[$email] ?? null) !== null) {
            $this->claim($existing, $password);
        }
        $found = (new Autodetect(!$this->ui->isAdmin()))->detect($email);
        $secret = $this->crypto->encrypt($password);
        $acc = Account::normalize([
            'email' => $email, 'name' => trim($this->ui->post('name')), 'language' => $this->ui->post('language'),
            'imap' => ($found['imap'] ?? ['host' => '', 'port' => 993, 'encryption' => 'ssl']) + ['password' => $secret],
            'smtp' => ($found['smtp'] ?? ['host' => '', 'port' => 465, 'encryption' => 'ssl']) + ['password' => $secret],
        ]);
        $this->ui->session->set(self::DRAFT, $acc);
        $notice = $found !== null
            ? [['ok', 'Server settings found via ' . $found['source'] . '. Check them and click "Test and save".']]
            : [['warn', 'No settings found automatically. Your mail provider\'s help pages list them (look for "IMAP" and "SMTP").']];
        $this->showForm($acc, true, $notice, ProviderHints::for($email, $acc['imap']['host'], $acc['smtp']['host']));
    }

    private function edit(array $stored): never
    {
        $this->ui->session->set(self::DRAFT, null);
        $this->showForm($stored, false);
    }

    /**
     * Someone adds an address that is set up already. Knowing its password gives the same rights as adding it:
     * they become an owner (and may use it). Otherwise they learn only that it exists.
     */
    private function claim(array $stored, string $password): never
    {
        $email = $stored['email'];
        if ($this->ui->isOwner($email)) {
            $this->ui->redirect('/admin/account?email=' . rawurlencode($email));
        }
        $acc = Account::withSecrets($stored, $this->crypto);
        $acc['imap']['password'] = $password;
        try {
            (new Imap($acc))->folders();
        } catch (Throwable) {
            $this->start($email . ' is already set up, and this password does not sign in to it. Ask an owner of the mailbox to give you access.');
        }
        $me = $this->ui->userId();
        $this->ui->users->setOwners($email, array_merge($stored['owners'], [$me]));
        $this->ui->cfg->save();
        $this->ui->users->setMailboxUsers($email, array_merge($this->ui->users->usersOf($email), [$me]), [$me => 'full']);
        $this->ui->session->flash('ok', 'The password is right – you are now an owner of ' . $email . '.');
        $this->ui->redirect('/admin/account?email=' . rawurlencode($email));
    }

    /** @param array|null $stored the saved account, or null while adding a new one */
    private function save(?array $stored): never
    {
        $base = $this->draftFor($stored);
        if ($base === null) {
            $this->start('The form expired. Please start again.');
        }
        $acc = $this->fromPost($base);
        // Whoever last changed the servers vouches for them; saving only sharing or permissions keeps that.
        $acc['public_only'] = $this->ui->isAdmin() ? false
            : ($stored !== null && !$this->serverChanged($acc, $stored, 'imap') && !$this->serverChanged($acc, $stored, 'smtp') ? $stored['public_only'] : true);
        $owners = $this->postedOwners();
        $notice = array_map(fn ($m) => ['err', $m], array_merge($this->validate($acc), $this->serverChangeProblems($acc, $stored),
            array_filter([$this->newPerson()[1]]),
            $owners === [] ? ['A mailbox needs at least one owner.'] : []));
        if ($notice === []) {
            [$ok, $notice] = $this->connectionTest($acc);
            if (!$ok && $this->ui->post('save_anyway') === '') {
                array_unshift($notice, ['err', 'The connection test failed. Fix the settings, or tick "Save anyway".']);
            } else {
                $this->persist($acc);
                $this->ui->users->setOwners($acc['email'], $owners);
                $this->ui->cfg->save();
                $this->ui->users->setMailboxUsers($acc['email'], $this->postedAccess(), $this->postedLevels());
                (new MailboxStatus($this->ui->cfg, $this->crypto))->check($acc);
                $this->ui->session->set(self::DRAFT, null);
                $this->ui->session->flash('ok', 'Saved ' . $acc['email'] . '.');
                $this->ui->redirect('/admin/account?email=' . rawurlencode($acc['email']));
            }
        }
        // Keep what was typed (incl. a new password) for the next attempt.
        $this->ui->session->set(self::DRAFT, $acc);
        $this->showForm($acc, $stored === null, $notice, ProviderHints::for($acc['email'], $acc['imap']['host'], $acc['smtp']['host']));
    }

    private function test(array $stored): never
    {
        [, $notice] = $this->connectionTest($stored);
        (new MailboxStatus($this->ui->cfg, $this->crypto))->check($stored);
        $this->showForm($stored, false, $notice);
    }

    private function remove(string $email): never
    {
        $all = $this->ui->cfg->get('accounts', []);
        unset($all[$email]);
        $this->ui->cfg->set('accounts', $all);
        $this->ui->cfg->save();
        $this->ui->users->setMailboxUsers($email, []);
        $this->ui->session->flash('ok', 'Removed ' . $email . '. No mail was deleted.');
        $this->ui->redirect('/admin');
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<string> ids of the people given access under "Who can use this mailbox" */
    private function postedAccess(): array
    {
        return array_map('strval', array_keys($this->postedLevels()));
    }

    /** @return array<string, string> id => level ("1" from older forms means full); "" and unknown values mean no access */
    private function postedLevels(): array
    {
        $out = [];
        $listable = $this->listable();
        foreach (is_array($_POST['access'] ?? null) ? $_POST['access'] : [] as $id => $level) {
            $level = $level === '1' ? 'full' : $level;
            if (in_array($level, Users::LEVELS, true) && in_array((string) $id, $listable, true)) {
                $out[(string) $id] = $level;
            }
        }
        $new = $this->newPerson()[0];
        if ($new !== null && in_array($this->ui->post('share_level'), Users::LEVELS, true)) {
            $out[$new] = $this->ui->post('share_level');
        }
        return $out;
    }

    /**
     * People the signed-in person may pick in the access table. Admins see everyone (they manage people anyway);
     * others only who already uses, owns or is paused in this mailbox – they add someone else by typing their login.
     * @return list<string>
     */
    private function listable(): array
    {
        if ($this->ui->isAdmin()) {
            return array_map('strval', array_keys($this->ui->users->all()));
        }
        $email = strtolower((string) ($_GET['email'] ?? ''));
        $acc = $this->ui->cfg->accounts()[$email] ?? null;
        $ids = [$this->ui->userId()];
        if ($acc !== null) {
            $u = $this->ui->users;
            $ids = array_merge($ids, $u->usersOf($email), $acc['owners'], $u->heldUsersOf($email), $u->heldOwnersOf($email));
        }
        return array_values(array_unique(array_map('strval', $ids)));
    }

    /** @return array{0: ?string, 1: ?string} the person typed under "Share with" (by login) and a problem, if any */
    private function newPerson(): array
    {
        if ($this->newPerson !== null) {
            return $this->newPerson;
        }
        $login = strtolower(trim($this->ui->post('share_login')));
        if ($login === '') {
            return $this->newPerson = [null, null];
        }
        if (!$this->ui->isAdmin() && !(new RateLimit($this->ui->cfg->dataDir))->hit('share:' . $this->ui->userId(), self::SHARE_LOOKUPS, 3600)) {
            return $this->newPerson = [null, 'Too many look-ups of people. Please try again in an hour.'];
        }
        $id = $this->ui->users->idByLogin($login);
        return $this->newPerson = $id === null
            ? [null, 'Nobody signs in with ' . $login . ' on this site. An admin can invite them under People.']
            : [$id, null];
    }

    /** @return list<string> ids of the people ticked as owners */
    private function postedOwners(): array
    {
        $posted = is_array($_POST['owners'] ?? null) ? array_map('strval', array_keys($_POST['owners'])) : [];
        $out = array_values(array_intersect($posted, $this->listable()));
        $new = $this->newPerson()[0];
        if ($new !== null && $this->ui->post('share_owner') !== '') {
            $out[] = $new;
        }
        return array_values(array_unique($out));
    }

    /**
     * A changed server (host, port, encryption, certificate check) gets the stored password only if it is typed again:
     * otherwise whoever can edit the form could send it to a server of their own and read it there.
     * Freshly typed passwords are new ciphertexts (random nonce), so they never equal a stored one.
     * @return list<string>
     */
    private function serverChangeProblems(array $acc, ?array $stored): array
    {
        if ($stored === null) {
            return [];
        }
        $storedSecrets = [$stored['imap']['password'], $stored['smtp']['password']];
        $out = [];
        foreach (['imap' => 'IMAP', 'smtp' => 'SMTP'] as $k => $label) {
            if ($this->serverChanged($acc, $stored, $k) && in_array($acc[$k]['password'], $storedSecrets, true)) {
                $out[] = 'You changed the ' . $label . ' server settings: please enter the ' . $label . ' password again.';
            }
        }
        return $out;
    }

    private function serverChanged(array $acc, array $stored, string $k): bool
    {
        foreach (['host', 'port', 'encryption', 'validate_cert'] as $f) {
            if ($acc[$k][$f] !== $stored[$k][$f]) {
                return true;
            }
        }
        return false;
    }

    /** The account the posted form edits: the session draft (same address) or the stored account. */
    private function draftFor(?array $stored): ?array
    {
        $draft = $this->ui->session->get(self::DRAFT);
        if (is_array($draft) && ($stored === null || $draft['email'] === $stored['email'])) {
            return $draft;
        }
        return $stored;
    }

    /** Applies the posted fields to $base; empty password fields keep the existing password. */
    private function fromPost(array $base): array
    {
        $acc = $base;
        $acc['name'] = trim($this->ui->post('name'));
        $acc['language'] = $this->ui->post('language');
        foreach (['imap', 'smtp'] as $k) {
            $p = is_array($_POST[$k] ?? null) ? $_POST[$k] : [];
            $str = fn (string $f) => is_string($p[$f] ?? null) ? trim($p[$f]) : '';
            $acc[$k] = [
                'host' => $str('host'), 'port' => (int) $str('port'), 'encryption' => $str('encryption'),
                'username' => $str('username'), 'validate_cert' => $str('skip_cert') === '',
                'password' => $str('password') !== '' ? $this->crypto->encrypt((string) $p['password']) : $base[$k]['password'],
            ];
        }
        if (is_string($_POST['smtp']['same_password'] ?? null)) {
            $acc['smtp']['password'] = $acc['imap']['password'];
        }
        $perm = is_array($_POST['permissions'] ?? null) ? $_POST['permissions'] : [];
        $acc['permissions'] = array_combine(Account::PERMISSIONS, array_map(fn ($x) => isset($perm[$x]), Account::PERMISSIONS));
        $safety = is_array($_POST['safety'] ?? null) ? $_POST['safety'] : [];
        $acc['safety'] = [
            'approval' => is_string($safety['approval'] ?? null) ? $safety['approval'] : 'new',
            'trusted' => preg_split('/[\s,;]+/', is_string($safety['trusted'] ?? null) ? $safety['trusted'] : '', -1, PREG_SPLIT_NO_EMPTY) ?: [],
            'max_per_hour' => (int) ($safety['max_per_hour'] ?? 10),
            'max_bulk' => (int) ($safety['max_bulk'] ?? 50),
        ];
        return Account::normalize($acc);
    }

    /** @return list<string> */
    private function validate(array $a): array
    {
        $e = [];
        foreach (['imap' => 'IMAP', 'smtp' => 'SMTP'] as $k => $label) {
            if (!Autodetect::validHost($a[$k]['host']) && !filter_var($a[$k]['host'], FILTER_VALIDATE_IP)) {
                $e[] = $label . ' server name is missing or invalid.';
            } elseif ($a['public_only'] && ($problem = NetGuard::hostProblem($a[$k]['host'])) !== null) {
                $e[] = $label . ': ' . $problem;
            }
            if ($a[$k]['port'] < 1 || $a[$k]['port'] > 65535) {
                $e[] = $label . ' port is invalid.';
            }
            if ($a[$k]['password'] === '') {
                $e[] = $label . ' password is missing.';
            }
        }
        return $e;
    }

    /** @return array{0: bool, 1: list<array{0: string, 1: string}>} overall result and messages */
    private function connectionTest(array $acc): array
    {
        try {
            $acc = Account::withSecrets($acc, $this->crypto);
        } catch (Throwable $e) {
            return [false, [['err', $e->getMessage()]]];
        }
        $lines = [];
        try {
            $im = new Imap($acc);
            $count = count($im->folders());
            $special = [];
            foreach (['sent' => 'Sent', 'drafts' => 'Drafts', 'trash' => 'Trash'] as $k => $label) {
                $special[] = $label . ': ' . ($im->specialFolder($k) ?? 'not found');
            }
            $lines[] = ['ok', 'IMAP: signed in, ' . $count . ' folders. ' . implode(', ', $special) . '.'];
        } catch (Throwable $e) {
            $lines[] = ['err', 'IMAP: ' . $e->getMessage()];
        }
        unset($im);
        $smtp = Smtp::test($acc['smtp'], $acc['email']);
        $lines[] = $smtp['ok'] ? ['ok', 'SMTP: signed in, sending works.'] : ['err', 'SMTP: ' . $smtp['error']];
        return [!in_array('err', array_column($lines, 0), true), $lines];
    }

    /** Writes the form fields into the stored account, keeping settings the form does not show (signature, folders ...). */
    private function persist(array $acc): void
    {
        $all = $this->ui->cfg->get('accounts', []);
        $raw = is_array($all[$acc['email']] ?? null) ? $all[$acc['email']] : [];
        foreach (['name', 'language', 'imap', 'smtp', 'permissions', 'safety', 'public_only'] as $k) {
            $raw[$k] = $acc[$k];
        }
        $all[$acc['email']] = $raw;
        $this->ui->cfg->set('accounts', $all);
        $this->ui->cfg->save();
    }

    /**
     * @param list<array{0: string, 1: string}> $notice
     * @param list<array> $hints provider-specific advice (app passwords etc.)
     */
    private function showForm(array $acc, bool $isNew, array $notice = [], array $hints = []): never
    {
        $failed = in_array('err', array_column($notice, 0), true);
        $this->ui->page(($isNew ? 'Add ' : '') . $acc['email'], 'account-form', [
            'acc' => $acc, 'isNew' => $isNew, 'notice' => $notice, 'languages' => I18n::LANGUAGES,
            'hints' => $hints, 'failed' => $failed,
            'people' => array_map(fn ($u) => $u['name'] . ' (' . $u['login'] . ')', array_intersect_key($this->ui->users->all(),
                array_flip(array_merge($this->listable(), array_filter([$this->newPerson()[0]]))))),
            'byAddress' => !$this->ui->isAdmin(),
            'access' => isset($_POST['access']) || ($this->ui->isPost() && $this->ui->post('action') === 'save') ? $this->postedLevels()
                : ($isNew ? [$this->ui->userId() => 'full'] : array_combine($ids = $this->ui->users->usersOf($acc['email']),
                    array_map(fn ($id) => Users::levelOf($this->ui->users->get($id), $acc['email']), $ids))),
            'held' => $isNew ? [] : array_fill_keys(array_merge($this->ui->users->heldUsersOf($acc['email']), $this->ui->users->heldOwnersOf($acc['email'])), true),
            'owners' => isset($_POST['owners']) || ($this->ui->isPost() && $this->ui->post('action') === 'save') ? $this->postedOwners()
                : ($isNew ? [$this->ui->userId()] : $acc['owners']),
            'activity' => $isNew ? [] : (new ActivityLog($this->ui->cfg->dataDir))->recent($acc['email'], false, 8),
            'action' => $this->ui->url('/admin/account' . ($isNew ? '' : '?email=' . rawurlencode($acc['email']))),
            'sameSmtpPassword' => $acc['smtp']['password'] === $acc['imap']['password'],
        ], $failed && $this->ui->post('action') === 'save' ? 400 : 200);
    }
}
