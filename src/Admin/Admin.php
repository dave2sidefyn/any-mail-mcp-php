<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\ActivityLog;
use AnyMailMcp\Config;
use AnyMailMcp\Crypto;
use AnyMailMcp\Http;
use AnyMailMcp\MailboxStatus;
use AnyMailMcp\OAuth;
use AnyMailMcp\RateLimit;
use AnyMailMcp\Setup\ProviderHints;
use AnyMailMcp\UpdateCheck;
use AnyMailMcp\Updater;
use AnyMailMcp\UserError;
use AnyMailMcp\Users;

/**
 * Router for the setup wizard (/setup), invitations (/invite) and the signed-in area (/admin...).
 * Everyone signs in here; owners manage their mailboxes, admins also people and the site. Plain HTML forms, no JavaScript.
 */
final class Admin
{
    private const ADMIN_ONLY = ['/admin/users', '/admin/recovery-key', '/admin/updates']; // /admin/account: adding is for admins, a mailbox's settings for its owners

    /** @param resource|null $requestLock see Updater */
    public static function handle(Config $cfg, OAuth $oauth, string $base, string $route, $requestLock = null): never
    {
        $ui = new Ui($cfg, $oauth, Session::forConfig($cfg), $base);
        if ($route === '/setup') {
            (new Setup($ui))->handle();
        }
        if ($route === '/help') {
            $ui->page('Guide', 'help', ['base' => $base, 'hints' => ProviderHints::all()]);
        }
        if (!$cfg->isInstalled()) {
            $ui->redirect('/setup');
        }
        if ($route === '/invite') {
            self::invite($ui);
        }
        if ($route === '/admin/login') {
            self::login($ui);
        }
        if ($ui->user() === null) {
            $ui->redirect('/admin/login');
        }
        if ($ui->isPost() && !$ui->session->checkCsrf()) {
            $ui->message('Session expired', 'The form was too old. Please go back and try again.', 400);
        }
        if (in_array($route, self::ADMIN_ONLY, true)) {
            $ui->requireAdmin();
        }
        match ($route) {
            '/admin', '/admin/' => self::dashboard($ui),
            '/admin/account' => (new Accounts($ui))->handle(),
            '/admin/users' => (new People($ui))->handle(),
            '/admin/signature' => (new Signatures($ui))->handle(),
            '/admin/activity' => self::activity($ui),
            '/admin/stats' => self::stats($ui),
            '/admin/approvals' => (new ApprovalsPage($ui))->handle(),
            '/admin/connections' => (new Connections($ui))->handle(),
            '/admin/profile', '/admin/password' => self::profile($ui),
            '/admin/logout' => self::logout($ui),
            '/admin/updates' => self::updates($ui, new Updater($cfg, $base, $requestLock)),
            '/admin/recovery-key' => self::recoveryKey($ui),
            default => $ui->message('Not found', 'This page does not exist.', 404),
        };
    }

    /**
     * The encryption key as recovery key, for admins after typing their password again: whoever has it can read
     * everything stored here, and it is the only way back when secret.key.php is lost.
     */
    private static function recoveryKey(Ui $ui): never
    {
        $key = $error = null;
        if ($ui->isPost() && $ui->post('action') === 'saved') {
            $ui->cfg->set('recovery_key_saved', ['by' => $ui->userId(), 'at' => time()]);
            $ui->cfg->save();
            $ui->session->flash('ok', 'Thanks – keep the recovery key somewhere safe, apart from your backups of this server.');
            $ui->redirect('/admin');
        }
        if ($ui->isPost()) {
            if (!(new RateLimit($ui->cfg->dataDir))->hit('recovery:' . $ui->userId(), 5, 900)) {
                $error = 'Too many attempts. Please wait 15 minutes.';
            } elseif ($ui->users->verify((string) $ui->user()['login'], $ui->post('password')) !== $ui->userId()) {
                $error = 'Wrong password.';
            } else {
                $key = (new Crypto($ui->cfg->dataDir))->recoveryKey();
            }
        }
        $saved = (array) $ui->cfg->get('recovery_key_saved', []);
        $ui->page('Recovery key', 'recovery-key', ['key' => $key, 'error' => $error,
            'saved' => $saved === [] ? null : ['name' => $ui->users->get((string) ($saved['by'] ?? ''))['name'] ?? 'someone', 'at' => (int) ($saved['at'] ?? 0)]],
            $error === null ? 200 : 403);
    }

    private static function login(Ui $ui): never
    {
        if ($ui->user() !== null) {
            $ui->redirect('/admin');
        }
        $error = null;
        if ($ui->isPost()) {
            [$id, $error] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $ui->post('login'), $ui->post('password'));
            if ($id !== null) {
                $ui->session->start($id);
                $ui->pinPublicUrl();
                $ui->redirect('/admin');
            }
        }
        $ui->page('Sign in', 'login', ['error' => $error, 'login' => $ui->post('login')], $error ? 403 : 200);
    }

    /** One-time link from an admin: the person chooses their password and is signed in. */
    private static function invite(Ui $ui): never
    {
        $token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
        $id = $ui->users->idByInvite($token);
        if ($id === null) {
            $ui->message('Link expired', 'This invitation link is invalid or expired (links work for 7 days and only once). Ask your administrator for a new one.', 410);
        }
        $user = $ui->users->get($id);
        $error = null;
        if ($ui->isPost()) {
            $error = Users::passwordProblem($ui->post('password'), $ui->post('password2'));
            if ($error === null) {
                $reset = $user['password_hash'] !== null; // a reset, not a first invitation
                $ui->users->setPassword($id, $ui->post('password'));
                if ($reset) {
                    $ui->users->pauseAccess($id); // an admin made the link: owners confirm before mailboxes open again
                }
                $ui->session->endAll($id);
                $ui->oauth->revokeUser($id); // a reset link also signs out apps connected with the old password
                $ui->session->start($id);
                $held = $ui->users->get($id)['held'];
                $paused = $reset && ($held['mailboxes'] !== [] || $held['owned'] !== []);
                $ui->session->flash($paused ? 'warn' : 'ok', $paused
                    ? 'Your new password is set. For safety, your mailboxes are paused until an owner of each gives access again – see below.'
                    : 'Welcome, ' . $user['name'] . '! Your password is set. Now connect Claude or ChatGPT.');
                $ui->redirect('/admin');
            }
        }
        $ui->page('Welcome to any-mail-mcp', 'invite', ['user' => $user, 'error' => $error,
            'mailboxes' => $ui->users->mailboxesOf($user)], $error ? 400 : 200);
    }

    private static function updates(Ui $ui, Updater $updater): never
    {
        $check = new UpdateCheck($ui->cfg);
        if ($ui->isPost() && $ui->post('action') === 'install') {
            self::install($ui, $updater, $check);
        }
        if ($ui->isPost()) {
            match ($ui->post('action')) {
                'off' => $ui->cfg->set('update_check', false),
                'on' => $ui->cfg->set('update_check', true),
                default => null,
            };
            $ui->cfg->save();
            if ($ui->post('action') !== 'off') {
                $st = $check->checkNow();
                $new = $check->available(false);
                $ui->session->flash($st['error'] !== null ? 'warn' : 'ok', $st['error'] !== null ? 'Could not reach GitHub: ' . $st['error']
                    : ($new !== null ? 'Version ' . $new['version'] . ' is available.' : 'You have the latest version.'));
            } else {
                $ui->session->flash('ok', 'This installation no longer checks for new versions.');
            }
            $ui->redirect('/admin/updates');
        }
        $ui->page('Updates', 'updates', ['enabled' => $check->enabled(), 'state' => $check->state(), 'new' => $check->available(false),
            'problem' => $updater->problem()]);
    }

    /** Installs exactly the version whose notes the admin saw. */
    private static function install(Ui $ui, Updater $updater, UpdateCheck $check): never
    {
        $version = $ui->post('version');
        $error = null;
        $checked = true;
        try {
            $st = $check->checkNow(); // fresh checksum
            $new = $check->available(false);
            if ($st['error'] !== null) {
                throw new UserError('Could not reach GitHub: ' . $st['error']);
            }
            if ($new === null || $new['version'] !== $version) {
                throw new UserError('Another version is out by now. Please have a look and start again.');
            }
            $checked = $updater->install($new);
        } catch (UserError $e) {
            $error = $e->getMessage();
        }
        // The files may be the new ones already: only use classes that are loaded (see Updater::replace).
        (new ActivityLog($ui->cfg->dataDir))->note('Admin area', 'update', null, \AnyMailMcp\McpServer::VERSION . ' → ' . mb_substr($version, 0, 40), $error,
            $ui->userId(), $ui->user()['name'] ?? null);
        $ui->session->flash($error === null ? 'ok' : 'warn', $error !== null ? 'Not updated: ' . $error
            : 'Version ' . $version . ' is installed.' . ($checked ? '' : ' This server cannot call itself, so please check that everything works. The previous files are in the folder .update/old.'));
        $ui->redirect('/admin/updates');
    }

    private static function logout(Ui $ui): never
    {
        if ($ui->isPost()) {
            $ui->session->end();
        }
        $ui->redirect('/admin/login');
    }

    private static function dashboard(Ui $ui): never
    {
        $status = new MailboxStatus($ui->cfg, new Crypto($ui->cfg->dataDir));
        $accounts = $ui->visibleAccounts();
        if ($ui->isPost() && $ui->post('action') === 'use_address' && $ui->isAdmin() && ($other = $ui->otherAddress()) !== null) {
            $ui->cfg->set('public_url', $other);
            $ui->cfg->save();
            $ui->session->flash('ok', 'This site now uses ' . $other . '. Reconnect your apps with the new connector URL.');
            Http::redirect($other . '/admin');
        }
        if ($ui->isPost() && $ui->post('action') === 'check') {
            foreach ($accounts as $acc) {
                $status->check($acc);
            }
            $ui->session->flash('ok', 'All mailboxes checked.');
            $ui->redirect('/admin');
        }
        foreach (array_diff_key($accounts, $status->all()) as $acc) {
            $status->check($acc); // first visit after adding a mailbox
        }
        $user = $ui->user();
        $users = $ui->users->all();
        $usedBy = [];
        foreach ($users as $u) {
            foreach ($u['mailboxes'] as $mb) {
                $level = Users::levelOf($u, $mb);
                $usedBy[$mb][] = $u['name'] . ($level === 'full' ? '' : ' (' . ($level === 'read' ? 'read only' : 'drafts') . ')');
            }
        }
        $mine = $ui->userId();
        // Admins also see that other mailboxes exist (address, owners, people, whether it connects) – nothing more.
        $others = $ui->isAdmin() ? array_diff_key($ui->cfg->accounts(), $accounts) : [];
        $ui->page('Overview', 'dashboard', [
            'mcpUrl' => $ui->url('/mcp'),
            'accounts' => $accounts,
            'others' => $others,
            'owned' => array_keys($ui->ownedAccounts()),
            'names' => array_map(fn ($u) => $u['name'], $users),
            'held' => $user['held'],
            'levels' => $user['levels'],
            'canAdd' => $ui->addMailboxProblem() === null,
            'heldOwners' => array_map(fn ($a) => $ui->users->heldOwnersOf($a['email']), $others),
            'mine' => $user['mailboxes'],
            'personal' => $user['signatures'],
            'usedBy' => $usedBy,
            'people' => count($users),
            'status' => $status->all(),
            'otherAddress' => $ui->isAdmin() ? $ui->otherAddress() : null,
            'dataInWebRoot' => $ui->isAdmin() && $ui->cfg->dataInWebRoot(),
            'saveRecoveryKey' => $ui->isAdmin() && Crypto::available() && $ui->cfg->get('recovery_key_saved') === null,
            'lastUse' => (new ActivityLog($ui->cfg->dataDir))->lastUse(),
            'connected' => $ui->oauth->clients($mine) !== []
                || array_filter((array) $ui->cfg->get('api_tokens', []), fn ($t) => ($t['user'] ?? Users::LEGACY_ADMIN) === $mine) !== [],
        ]);
    }

    private static function activity(Ui $ui): never
    {
        $accounts = $ui->visibleAccounts();
        $account = isset($_GET['account']) && isset($accounts[(string) $_GET['account']]) ? (string) $_GET['account'] : null;
        $all = $ui->users->all();
        // People see their own activity, owners everything in their mailboxes (optionally filtered by person).
        // Being admin adds nothing: entries name subjects and recipients.
        $owner = $ui->ownedAccounts() !== [];
        $person = $owner
            ? (isset($_GET['person']) && isset($all[(string) $_GET['person']]) ? (string) $_GET['person'] : null)
            : $ui->userId();
        $changes = ($_GET['changes'] ?? '') === '1';
        $names = array_map(fn ($u) => $u['name'], $all);
        $entries = (new ActivityLog($ui->cfg->dataDir))->recent($account, $changes, 300, $person, fn ($x) => $ui->canSee($x));
        $others = array_filter($entries, fn ($x) => ($x['user'] ?? null) !== null && $x['user'] !== $ui->userId()) !== [];
        $ui->page('Activity', 'activity', [
            'entries' => $entries, 'showNames' => $owner && (count($all) > 1 || $others),
            'accounts' => array_keys($accounts), 'account' => $account, 'changes' => $changes,
            'people' => $owner && count($all) > 1 ? $names : [], 'person' => $person, 'names' => $names,
        ]);
    }

    private static function stats(Ui $ui): never
    {
        $days = in_array((int) ($_GET['days'] ?? 30), [7, 30, 90, 365], true) ? (int) ($_GET['days'] ?? 30) : 30;
        $all = $ui->users->all();
        // Same rule as the activity log: details for your own use and for mailboxes you own. Admins get the rest as one number.
        $owner = $ui->ownedAccounts() !== [];
        $person = $owner && isset($_GET['person']) && isset($all[(string) $_GET['person']]) ? (string) $_GET['person'] : null;
        $s = (new \AnyMailMcp\Stats($ui->cfg->dataDir))->summary($days, $person,
            fn (?string $user, ?string $account) => $ui->canSee(['user' => $user, 'account' => $account]));
        if (!$ui->isAdmin()) {
            $s['hidden'] = 0;
        }
        $ui->page('Statistics', 'stats', [
            's' => $s, 'days' => $days, 'person' => $person, 'owner' => $owner,
            'names' => array_map(fn ($u) => $u['name'], $all) + $s['names'],
            'people' => $owner && count($all) > 1 ? array_map(fn ($u) => $u['name'], $all) : [],
            'peopleTotal' => count($all), 'mailboxesTotal' => count($ui->visibleAccounts()),
        ]);
    }

    private static function profile(Ui $ui): never
    {
        $user = $ui->user();
        $error = null;
        if ($ui->isPost() && $ui->post('action') === 'name') {
            $name = trim($ui->post('name'));
            $login = strtolower(trim($ui->post('login')));
            $error = $name === '' ? 'Please enter your name.' : Users::loginProblem($login);
            if ($error === null && $login !== $user['login']) {
                // A new login is a new way in: confirm it with the current password.
                [$ok, $problem] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $user['login'], $ui->post('current'));
                $error = $ok === null ? ($ui->post('current') === '' ? 'Enter your current password to change your login.' : $problem) : null;
            }
            if ($error === null) {
                try {
                    $ui->users->update($ui->userId(), ['name' => mb_substr($name, 0, 80), 'login' => $login]);
                    $ui->session->flash('ok', $login !== $user['login'] ? 'Saved. You sign in with ' . $login . ' from now on.' : 'Saved.');
                    $ui->redirect('/admin/profile');
                } catch (\AnyMailMcp\UserError $x) {
                    $error = $x->getMessage();
                }
            }
        }
        if ($ui->isPost() && $ui->post('action') === 'password') {
            [$ok, $error] = $ui->oauth->checkLogin(Http::clientIp($ui->cfg), $user['login'], $ui->post('current'));
            $error ??= Users::passwordProblem($ui->post('password'), $ui->post('password2'));
            if ($ok !== null && $error === null) {
                $ui->users->setPassword($ui->userId(), $ui->post('password'));
                $ui->session->endAll($ui->userId());
                $ui->oauth->revokeUser($ui->userId()); // apps connected with the old password must sign in again
                $ui->session->start($ui->userId());
                $ui->session->flash('ok', 'Password changed. For safety, all your apps were signed out – reconnect Claude or ChatGPT with the new password.');
                $ui->redirect('/admin/profile');
            }
        }
        $ui->page('Your profile', 'profile', ['user' => $user, 'error' => $error,
            'mailboxes' => $ui->users->mailboxesOf($user)], $error ? 400 : 200);
    }
}
