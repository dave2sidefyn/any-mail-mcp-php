<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * People who use this installation, stored in config under "users":
 *
 *   id => [
 *     name, login (e-mail, lower case), role: admin|user,
 *     password_hash  null until the invitation was accepted
 *     invite_hash, invite_exp   one-time invitation link (sha256 of the token)
 *     mailboxes      list of mailbox addresses this person may use through Claude/ChatGPT
 *     levels         [mailbox => read|drafts|full]  what they may do there (missing = full), see LEVELS
 *     signatures     [mailbox => [text, html]]  personal signature per mailbox (falls back to the mailbox signature)
 *     held           [mailboxes, owned, since]  access paused after a password reset (see pauseAccess)
 *     created
 *   ]
 *
 * Admins manage people and the installation. Each mailbox has its own owners (accounts[email].owners, see Account):
 * only they change its settings and decide who may use it. Admins see that a mailbox exists, never its content.
 * Everyone (owners and admins too) uses in Claude/ChatGPT only the mailboxes listed under "mailboxes".
 */
final class Users
{
    public const ROLES = ['admin', 'user'];
    /**
     * How much a person may do in a mailbox shared with them, set by its owners. The mailbox permissions stay the upper limit.
     *   read    read, search, open attachments – nothing changes in the mailbox
     *   drafts  also drafts (incl. replies and forwards as drafts) and flags
     *   full    everything the mailbox permits (send, move, delete, folders)
     */
    public const LEVELS = ['read', 'drafts', 'full'];
    public const INVITE_TTL = 7 * 86400;
    /** Login of the account created from a pre-1.0 single admin password. */
    public const LEGACY_ADMIN = 'admin';

    public function __construct(private readonly Config $cfg)
    {
    }

    /** @return array<string, array> id => normalized user */
    public function all(): array
    {
        $out = [];
        foreach ((array) $this->cfg->get('users', []) as $id => $u) {
            if (is_array($u)) {
                $out[(string) $id] = self::normalize($u);
            }
        }
        uasort($out, fn ($a, $b) => [$a['role'] !== 'admin', strtolower($a['name'])] <=> [$b['role'] !== 'admin', strtolower($b['name'])]);
        return $out;
    }

    public function get(?string $id): ?array
    {
        return $id === null ? null : ($this->all()[$id] ?? null);
    }

    public function idByLogin(string $login): ?string
    {
        $login = strtolower(trim($login));
        foreach ($this->all() as $id => $u) {
            if ($login !== '' && $u['login'] === $login) {
                return (string) $id;
            }
        }
        return null;
    }

    /** id of the user if login and password match, else null (constant-time-ish: always runs one password_verify). */
    public function verify(string $login, string $password): ?string
    {
        $id = $this->idByLogin($login);
        $hash = $id !== null ? $this->get($id)['password_hash'] : null;
        if ($hash === null) {
            password_hash($password, PASSWORD_DEFAULT); // same cost as a real check, so unknown logins are not faster
            return null;
        }
        return password_verify($password, $hash) ? $id : null;
    }

    public static function passwordProblem(string $pw, string $repeat): ?string
    {
        return match (true) {
            mb_strlen($pw) < 12 => 'The password needs at least 12 characters.',
            $pw !== $repeat => 'The two passwords differ.',
            default => null,
        };
    }

    public static function loginProblem(string $login): ?string
    {
        return filter_var($login, FILTER_VALIDATE_EMAIL) || $login === self::LEGACY_ADMIN ? null : 'Please enter a valid e-mail address.';
    }

    /** Creates a person; returns [id, invite token] (token null when a password is given). */
    public function create(string $name, string $login, string $role, array $mailboxes, ?string $password = null): array
    {
        $login = strtolower(trim($login));
        if ($this->idByLogin($login) !== null) {
            throw new UserError($login . ' already has an account.');
        }
        do {
            $id = bin2hex(random_bytes(6));
        } while (ctype_digit($id)); // PHP turns all-digit array keys into integers
        $users = (array) $this->cfg->get('users', []);
        $users[$id] = ['name' => trim($name) ?: $login, 'login' => $login, 'role' => in_array($role, self::ROLES, true) ? $role : 'user',
            'password_hash' => $password !== null ? password_hash($password, PASSWORD_DEFAULT) : null,
            'mailboxes' => array_values(array_unique($mailboxes)), 'signatures' => [], 'created' => time()];
        $this->cfg->set('users', $users);
        $token = $password === null ? $this->setInvite($id) : null;
        $this->cfg->save();
        return [$id, $token];
    }

    /** New one-time link to set a (new) password; the old password keeps working until it is used. */
    public function newInvite(string $id): string
    {
        $token = $this->setInvite($id);
        $this->cfg->save();
        return $token;
    }

    private function setInvite(string $id): string
    {
        $token = bin2hex(random_bytes(24));
        $this->change($id, fn (array &$u) => [$u['invite_hash'], $u['invite_exp']] = [hash('sha256', $token), time() + self::INVITE_TTL]);
        return $token;
    }

    public function idByInvite(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        foreach ($this->all() as $id => $u) {
            if ($u['invite_hash'] !== null && hash_equals($u['invite_hash'], $hash) && $u['invite_exp'] > time()) {
                return (string) $id;
            }
        }
        return null;
    }

    public function setPassword(string $id, string $password): void
    {
        $this->change($id, function (array &$u) use ($password): void {
            $u['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $u['invite_hash'] = $u['invite_exp'] = null;
        });
        $this->cfg->save();
    }

    /** @param array{name?: string, login?: string, role?: string, mailboxes?: list<string>} $fields */
    public function update(string $id, array $fields): void
    {
        if (isset($fields['login'])) {
            $fields['login'] = strtolower(trim($fields['login']));
            $other = $this->idByLogin($fields['login']);
            if ($other !== null && $other !== $id) {
                throw new UserError($fields['login'] . ' already has an account.');
            }
        }
        if (isset($fields['role']) && $fields['role'] !== 'admin' && $this->isLastAdmin($id)) {
            throw new UserError('At least one admin is needed.');
        }
        $this->change($id, function (array &$u) use ($fields): void {
            foreach (['name', 'login', 'role'] as $k) {
                if (isset($fields[$k])) {
                    $u[$k] = $fields[$k];
                }
            }
            if (isset($fields['mailboxes'])) {
                $u['mailboxes'] = array_values(array_unique($fields['mailboxes']));
                $u['levels'] = array_intersect_key($u['levels'], array_flip($u['mailboxes']));
            }
        });
        $this->cfg->save();
    }

    /** Personal signature of a person for one mailbox; null text and html removes it. */
    public function setSignature(string $id, string $mailbox, ?string $text, ?string $html): void
    {
        $this->change($id, function (array &$u) use ($mailbox, $text, $html): void {
            if ($text === null && $html === null) {
                unset($u['signatures'][$mailbox]);
            } else {
                $u['signatures'][$mailbox] = ['text' => $text, 'html' => $html];
            }
        });
        $this->cfg->save();
    }

    public function remove(string $id): void
    {
        if ($this->isLastAdmin($id)) {
            throw new UserError('At least one admin is needed.');
        }
        $users = (array) $this->cfg->get('users', []);
        unset($users[$id]);
        $this->cfg->set('users', $users);
        $accounts = (array) $this->cfg->get('accounts', []);
        foreach ($accounts as &$acc) {
            if (is_array($acc) && isset($acc['owners'])) {
                $acc['owners'] = array_values(array_diff(array_map('strval', (array) $acc['owners']), [$id]));
            }
        }
        unset($acc);
        $this->cfg->set('accounts', $accounts);
        $this->cfg->save();
    }

    /** Sets who owns a mailbox (unknown ids are dropped); owning again ends a pause. Does not save. */
    public function setOwners(string $mailbox, array $ids): void
    {
        $accounts = (array) $this->cfg->get('accounts', []);
        if (!is_array($accounts[$mailbox] ?? null)) {
            throw new UserError('Unknown mailbox.');
        }
        $ids = array_values(array_intersect(array_unique(array_map('strval', $ids)), array_keys($this->all())));
        $accounts[$mailbox]['owners'] = $ids;
        $this->cfg->set('accounts', $accounts);
        foreach ($ids as $id) {
            $this->change($id, fn (array &$u) => $u['held']['owned'] = array_values(array_diff($u['held']['owned'], [$mailbox])));
        }
    }

    /**
     * A password reset link is made by an admin, so whoever uses it might not be the person. Their mailboxes are paused:
     * removed from what they use and own, remembered under "held". An owner gives access back in the mailbox settings;
     * the person also gets it back by adding the mailbox again with its password. Saves.
     */
    public function pauseAccess(string $id): void
    {
        $owned = array_keys(array_filter($this->cfg->accounts(), fn ($a) => in_array($id, $a['owners'], true)));
        $accounts = (array) $this->cfg->get('accounts', []);
        foreach ($owned as $mb) {
            $accounts[$mb]['owners'] = array_values(array_diff(array_map('strval', (array) $accounts[$mb]['owners']), [$id]));
        }
        $this->cfg->set('accounts', $accounts);
        $this->change($id, function (array &$u) use ($owned): void {
            $u['held'] = [
                'mailboxes' => array_values(array_unique(array_merge($u['held']['mailboxes'], $u['mailboxes']))),
                'owned' => array_values(array_unique(array_merge($u['held']['owned'], $owned))),
                'since' => time(),
            ];
            $u['mailboxes'] = [];
        });
        $this->cfg->save();
    }

    /** @return list<string> ids of people whose ownership of the mailbox is paused */
    public function heldOwnersOf(string $mailbox): array
    {
        return self::ids(array_filter($this->all(), fn ($u) => in_array($mailbox, $u['held']['owned'], true)));
    }

    /** @return list<string> ids of people whose use of the mailbox is paused */
    public function heldUsersOf(string $mailbox): array
    {
        return self::ids(array_filter($this->all(), fn ($u) => in_array($mailbox, $u['held']['mailboxes'], true)));
    }

    public function owns(string $id, string $mailbox): bool
    {
        return in_array($id, $this->cfg->accounts()[$mailbox]['owners'] ?? [], true);
    }

    /**
     * Mailboxes from before owners existed are owned by the admins of that moment – they managed them until now,
     * so nothing changes for them. Runs once per mailbox: an empty owner list (everyone left) stays empty.
     */
    public function migrateOwners(): void
    {
        $accounts = (array) $this->cfg->get('accounts', []);
        $missing = array_filter($accounts, fn ($a) => is_array($a) && !array_key_exists('owners', $a));
        if ($missing === [] || $this->cfg->get('users', []) === []) {
            return;
        }
        $admins = self::ids(array_filter($this->all(), fn ($u) => $u['role'] === 'admin'));
        foreach (array_keys($missing) as $email) {
            $accounts[$email]['owners'] = $admins;
        }
        $this->cfg->set('accounts', $accounts);
        $this->cfg->save();
    }

    /**
     * Gives (or takes away) one mailbox to/from a set of people.
     * @param array<string, string> $levels id => level for the people in $ids; others keep theirs (new ones: full)
     */
    public function setMailboxUsers(string $mailbox, array $ids, array $levels = []): void
    {
        $users = (array) $this->cfg->get('users', []);
        foreach ($users as $id => &$u) {
            $list = array_values(array_diff((array) ($u['mailboxes'] ?? []), [$mailbox]));
            $u['levels'] = (array) ($u['levels'] ?? []);
            if (in_array((string) $id, $ids, true)) {
                $list[] = $mailbox;
                $level = $levels[(string) $id] ?? $u['levels'][$mailbox] ?? 'full';
                $u['levels'][$mailbox] = in_array($level, self::LEVELS, true) ? $level : 'full';
            } else {
                unset($u['levels'][$mailbox]);
            }
            $u['mailboxes'] = $list;
            if (in_array((string) $id, $ids, true) && isset($u['held']['mailboxes'])) { // using it again ends a pause
                $u['held']['mailboxes'] = array_values(array_diff((array) $u['held']['mailboxes'], [$mailbox]));
            }
            if (!in_array((string) $id, $ids, true)) {
                unset($u['signatures'][$mailbox]);
            }
        }
        unset($u);
        $this->cfg->set('users', $users);
        $this->cfg->save();
    }

    /** What a person may do in a mailbox they use (see LEVELS). */
    public static function levelOf(array $user, string $mailbox): string
    {
        return $user['levels'][$mailbox] ?? 'full';
    }

    /** @return list<string> ids of the people who may use a mailbox */
    public function usersOf(string $mailbox): array
    {
        return self::ids(array_filter($this->all(), fn ($u) => in_array($mailbox, $u['mailboxes'], true)));
    }

    /** @return list<string> mailboxes a person may use (only those that still exist) */
    public function mailboxesOf(array $user): array
    {
        return array_values(array_intersect($user['mailboxes'], array_keys($this->cfg->accounts())));
    }

    public function isLastAdmin(string $id): bool
    {
        $admins = self::ids(array_filter($this->all(), fn ($u) => $u['role'] === 'admin'));
        return $admins === [$id];
    }

    /** Turns the single admin password of older installations into an admin account with access to every mailbox. */
    public function migrateLegacy(): void
    {
        $hash = $this->cfg->get('admin_password_hash');
        if (!is_string($hash) || $hash === '' || $this->cfg->get('users', []) !== []) {
            return;
        }
        $this->cfg->set('users', [self::LEGACY_ADMIN => [
            'name' => 'Admin', 'login' => self::LEGACY_ADMIN, 'role' => 'admin', 'password_hash' => $hash,
            'mailboxes' => array_keys($this->cfg->accounts()), 'signatures' => [], 'created' => time(),
        ]]);
        $this->cfg->set('admin_password_hash', null);
        $this->cfg->save();
    }

    /**
     * Ids as strings: PHP turns all-digit array keys into integers, and ids are compared strictly.
     * @return list<string>
     */
    private static function ids(array $users): array
    {
        return array_map('strval', array_keys($users));
    }

    /** @param callable(array &$user): mixed $fn */
    private function change(string $id, callable $fn): void
    {
        $users = (array) $this->cfg->get('users', []);
        if (!isset($users[$id])) {
            throw new UserError('Unknown person.');
        }
        $u = self::normalize($users[$id]);
        $fn($u);
        $users[$id] = $u;
        $this->cfg->set('users', $users);
    }

    private static function normalize(array $u): array
    {
        $sigs = [];
        foreach ((array) ($u['signatures'] ?? []) as $mb => $s) {
            if (is_array($s)) {
                $sigs[(string) $mb] = ['text' => is_string($s['text'] ?? null) && $s['text'] !== '' ? $s['text'] : null,
                    'html' => is_string($s['html'] ?? null) && $s['html'] !== '' ? $s['html'] : null];
            }
        }
        return [
            'name' => (string) ($u['name'] ?? ''),
            'login' => strtolower((string) ($u['login'] ?? '')),
            'role' => in_array($u['role'] ?? null, self::ROLES, true) ? $u['role'] : 'user',
            'password_hash' => is_string($u['password_hash'] ?? null) ? $u['password_hash'] : null,
            'invite_hash' => is_string($u['invite_hash'] ?? null) ? $u['invite_hash'] : null,
            'invite_exp' => (int) ($u['invite_exp'] ?? 0),
            'mailboxes' => array_values(array_map('strtolower', array_filter((array) ($u['mailboxes'] ?? []), 'is_string'))),
            'signatures' => $sigs,
            'levels' => array_filter(array_map('strval', array_change_key_case((array) ($u['levels'] ?? []))), fn ($l) => in_array($l, self::LEVELS, true)),
            'held' => [
                'mailboxes' => array_values(array_map('strval', (array) ($u['held']['mailboxes'] ?? []))),
                'owned' => array_values(array_map('strval', (array) ($u['held']['owned'] ?? []))),
                'since' => (int) ($u['held']['since'] ?? 0),
            ],
            'created' => (int) ($u['created'] ?? 0),
        ];
    }
}
