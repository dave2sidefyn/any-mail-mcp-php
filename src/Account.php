<?php
declare(strict_types=1);

namespace AnyMailMcp;

use AnyMailMcp\Mail\Signature;

/**
 * Account record as stored in config (all keys optional except email and servers):
 *
 *   email        'info@example.com'
 *   name         display name for From:
 *   language     'en' | 'de'  (texts the server writes into mails, e.g. invite replies)
 *   imap         [host, port, encryption: ssl|starttls|none, username, password, validate_cert]
 *   smtp         [host, port, encryption: ssl|starttls|none, username, password, validate_cert]
 *   folders      [sent, drafts, trash]   null = detect (SPECIAL-USE flags, then common names)
 *   permissions  [send, move, delete, folders]   all false by default; drafts and flags are always allowed
 *   signature    [text, html, variants, name, closing, named => [name => [variants, closing]], images => [key => file], images_mode]   see Mail\Signature
 *   safety       [approval: new|always|never, trusted: [address or @domain], max_per_hour, max_bulk]   see SendGuard
 *   owners       list of person ids (see Users) who manage the mailbox: settings, password, who may use it, signature,
 *                its whole activity and approvals. Admins of the installation are not owners by role – they see that
 *                a mailbox exists, never what is in it. Missing in configs from before 1.1 (see Users::migrateOwners).
 *   public_only  true when its server settings were last saved by someone who is not an admin: then the IMAP and
 *                SMTP hosts must resolve to public addresses before every connection (see NetGuard)
 */
final class Account
{
    public const PERMISSIONS = ['send', 'move', 'delete', 'folders'];

    public static function normalize(array $a): array
    {
        $email = strtolower(trim((string) ($a['email'] ?? '')));
        $server = static function (array $s, int $port, string $enc) use ($email): array {
            return [
                'host' => strtolower(trim((string) ($s['host'] ?? ''))),
                'port' => (int) ($s['port'] ?? $port),
                'encryption' => in_array($s['encryption'] ?? null, ['ssl', 'starttls', 'none'], true) ? $s['encryption'] : $enc,
                'username' => (string) ($s['username'] ?? $email),
                'password' => (string) ($s['password'] ?? ''),
                'validate_cert' => (bool) ($s['validate_cert'] ?? true),
            ];
        };
        $perm = (array) ($a['permissions'] ?? []);
        return [
            'email' => $email,
            'name' => (string) ($a['name'] ?? ''),
            'public_only' => (bool) ($a['public_only'] ?? false),
            'owners' => array_values(array_unique(array_map('strval', array_filter((array) ($a['owners'] ?? []), 'is_scalar')))),
            'language' => in_array($a['language'] ?? 'en', I18n::LANGUAGES, true) ? $a['language'] : 'en',
            'imap' => $server((array) ($a['imap'] ?? []), 993, 'ssl'),
            'smtp' => $server((array) ($a['smtp'] ?? []), 587, 'starttls'),
            'folders' => [
                'sent' => self::str($a['folders']['sent'] ?? null),
                'drafts' => self::str($a['folders']['drafts'] ?? null),
                'trash' => self::str($a['folders']['trash'] ?? null),
            ],
            'permissions' => array_combine(self::PERMISSIONS, array_map(fn ($p) => (bool) ($perm[$p] ?? false), self::PERMISSIONS)),
            'save_sent' => is_bool($a['save_sent'] ?? null) ? $a['save_sent']
                // These providers file messages sent over SMTP into Sent themselves; appending would duplicate them.
                : !preg_match('/(^|\.)(gmail\.com|googlemail\.com|office365\.com|outlook\.com)$/', strtolower((string) ($a['smtp']['host'] ?? ''))),
            'safety' => [
                'approval' => in_array($a['safety']['approval'] ?? null, ['new', 'always', 'never'], true) ? $a['safety']['approval'] : 'new',
                'trusted' => array_values(array_unique(array_filter(array_map(
                    fn ($t) => strtolower(trim((string) $t)),
                    (array) ($a['safety']['trusted'] ?? []),
                ), fn ($t) => preg_match('/^(@?[a-z0-9.-]+\.[a-z]{2,}|[^@\s]+@[a-z0-9.-]+\.[a-z]{2,})$/', $t) === 1))),
                'max_per_hour' => max(1, min(500, (int) ($a['safety']['max_per_hour'] ?? 10))),
                'max_bulk' => max(1, min(1000, (int) ($a['safety']['max_bulk'] ?? 50))),
            ],
            'signature' => [
                'text' => self::str($a['signature']['text'] ?? null),
                'html' => self::str($a['signature']['html'] ?? null),
                'variants' => self::variants($a['signature']['variants'] ?? []),
                'name' => self::signatureName($a['signature']['name'] ?? null) ?? Signature::DEFAULT_NAME,
                'closing' => is_string($a['signature']['closing'] ?? null) ? trim($a['signature']['closing']) : null,
                'named' => self::namedSignatures((array) ($a['signature']['named'] ?? []), self::signatureName($a['signature']['name'] ?? null) ?? Signature::DEFAULT_NAME),
                'images' => array_map('strval', (array) ($a['signature']['images'] ?? [])),
                'images_mode' => ($a['signature']['images_mode'] ?? 'link') === 'embed' ? 'embed' : 'link',
            ],
        ];
    }

    /**
     * Copy of the account with decrypted server passwords, for connecting. Every connection goes through here,
     * so this is also where a mailbox set up by someone who is not an admin is kept off private networks.
     */
    public static function withSecrets(array $a, Crypto $crypto): array
    {
        if ($a['public_only'] ?? false) {
            foreach (['imap' => 'IMAP', 'smtp' => 'SMTP'] as $k => $label) {
                if (($problem = NetGuard::hostProblem($a[$k]['host'])) !== null) {
                    throw new UserError($label . ': ' . $problem);
                }
            }
        }
        foreach (['imap', 'smtp'] as $k) {
            $a[$k]['password'] = $crypto->decrypt($a[$k]['password']);
        }
        return $a;
    }

    public static function requirePermission(array $a, string $permission, string $what): void
    {
        if (($a['level'] ?? 'full') !== 'full') {
            self::denyLevel($a, $what);
        }
        if (empty($a['permissions'][$permission])) {
            throw new UserError(sprintf(
                '%s is not allowed for %s. An owner of the mailbox can enable the "%s" permission.',
                $what, $a['email'], $permission,
            ));
        }
    }

    /**
     * Narrows an account to what a person may do there (Users::LEVELS): below "full" the mailbox permissions are off;
     * "read" also forbids drafts and flags (checked in Tools). Adds "level".
     */
    public static function forLevel(array $a, string $level): array
    {
        $a['level'] = $level;
        if ($level !== 'full') {
            $a['permissions'] = array_fill_keys(self::PERMISSIONS, false);
        }
        return $a;
    }

    public static function denyLevel(array $a, string $what): never
    {
        throw new UserError(sprintf(
            '%s is not possible: your access to %s is "%s". An owner of the mailbox can give you more.',
            $what, $a['email'], ['read' => 'read only', 'drafts' => 'read and drafts'][$a['level'] ?? 'read'] ?? (string) $a['level'],
        ));
    }

    /** A valid signature name (lower case letters, digits, - and _), or null. */
    public static function signatureName(mixed $v): ?string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        return preg_match(Signature::NAME_PATTERN, $v) ? $v : null;
    }

    private static function variants(mixed $list): array
    {
        return array_values(array_filter(array_map(
            fn ($v) => is_array($v) ? array_filter(['text' => self::str($v['text'] ?? null), 'html' => self::str($v['html'] ?? null)]) : [],
            (array) $list,
        )));
    }

    private static function namedSignatures(array $named, string $defaultName): array
    {
        $out = [];
        foreach ($named as $name => $set) {
            $name = self::signatureName($name);
            if ($name === null || $name === $defaultName || isset($out[$name]) || !is_array($set)) {
                continue;
            }
            $out[$name] = ['variants' => self::variants($set['variants'] ?? []),
                'closing' => is_string($set['closing'] ?? null) ? trim($set['closing']) : null];
        }
        return $out;
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
