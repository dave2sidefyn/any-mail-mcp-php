<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\Config;
use AnyMailMcp\Http;
use AnyMailMcp\OAuth;
use AnyMailMcp\Page;
use AnyMailMcp\Users;
use AnyMailMcp\View;

/** What every admin page needs: config, session, the signed-in person, URLs and page rendering. */
final class Ui
{
    public readonly Users $users;

    public function __construct(
        public readonly Config $cfg,
        public readonly OAuth $oauth,
        public readonly Session $session,
        public readonly string $base,
    ) {
        $this->users = new Users($cfg);
    }

    /** The signed-in person (normalized, see Users) or null. */
    public function user(): ?array
    {
        $id = $this->session->userId();
        return $id === null ? null : $this->users->get($id);
    }

    public function userId(): string
    {
        return (string) $this->session->userId();
    }

    public function isAdmin(): bool
    {
        return ($this->user()['role'] ?? null) === 'admin';
    }

    public function requireAdmin(): void
    {
        if (!$this->isAdmin()) {
            $this->message('Admins only', 'Only an admin can open this page.', 403);
        }
    }

    /** Mailboxes the signed-in person uses or owns – the only ones whose details they may see. Being admin adds none. */
    public function visibleAccounts(): array
    {
        $mine = $this->user()['mailboxes'] ?? [];
        return array_filter($this->cfg->accounts(), fn ($a) => in_array($a['email'], $mine, true) || $this->isOwner($a['email']));
    }

    /**
     * Why the signed-in person cannot add a mailbox now, or null. Admins always may; others when the installation allows
     * it (People → settings) and they own fewer than the limit.
     */
    public function addMailboxProblem(): ?string
    {
        if ($this->isAdmin()) {
            return null;
        }
        if ($this->cfg->get('allow_user_mailboxes') !== true) {
            return 'Only admins can add mailboxes on this site. Ask an admin – or the owner of a mailbox to give you access.';
        }
        $max = $this->maxMailboxesPerUser();
        return count($this->ownedAccounts()) >= $max
            ? 'You own ' . $max . ' mailboxes, the most this site allows per person. Ask an admin to raise the limit.' : null;
    }

    public function maxMailboxesPerUser(): int
    {
        return max(1, min(100, (int) ($this->cfg->get('max_mailboxes_per_user') ?? 5)));
    }

    /** Mailboxes the signed-in person owns: they change its settings and see everyone's activity and approvals in it. */
    public function ownedAccounts(): array
    {
        return array_filter($this->cfg->accounts(), fn ($a) => $this->isOwner($a['email']));
    }

    public function isOwner(string $mailbox): bool
    {
        $id = $this->session->userId();
        return $id !== null && in_array($id, $this->cfg->accounts()[$mailbox]['owners'] ?? [], true);
    }

    /**
     * An activity entry or approval is visible to the owners of its mailbox, and to the person it belongs to while they
     * still use or own that mailbox – not after losing access (e.g. paused after a password reset): entries name
     * subjects and recipients, approvals hold whole e-mails.
     */
    public function canSee(array $item): bool
    {
        $account = is_string($item['account'] ?? null) ? $item['account'] : null;
        if ($account !== null && $this->isOwner($account)) {
            return true;
        }
        return ($item['user'] ?? null) === $this->userId()
            && ($account === null || in_array($account, $this->user()['mailboxes'] ?? [], true));
    }

    /** Pins the site address on the first admin sign-in over HTTPS (see Http::baseUrl). */
    public function pinPublicUrl(): void
    {
        $fixed = $this->cfg->get('public_url');
        if ((!is_string($fixed) || $fixed === '') && !Http::isLocal() && Http::isHttps($this->cfg) && $this->isAdmin()) {
            $this->cfg->set('public_url', Http::detectedBaseUrl($this->cfg));
            $this->cfg->save();
        }
    }

    /** The address this request came in on, when it differs from the pinned one (domain moved). */
    public function otherAddress(): ?string
    {
        $fixed = $this->cfg->get('public_url');
        $here = Http::detectedBaseUrl($this->cfg);
        return is_string($fixed) && $fixed !== '' && !Http::isLocal() && Http::isHttps($this->cfg) && rtrim($fixed, '/') !== $here ? $here : null;
    }

    /** Requests waiting for the signed-in person: their own, and everyone's in mailboxes they own. */
    public function pendingApprovals(): int
    {
        $queue = new \AnyMailMcp\Approvals($this->cfg->dataDir);
        return count(array_filter($queue->list(), fn ($item) => $this->canSee($item)));
    }

    public function url(string $path): string
    {
        return $this->base . $path;
    }

    public function redirect(string $path): never
    {
        Http::redirect($this->url($path));
    }

    public function isPost(): bool
    {
        return Http::method() === 'POST';
    }

    public function post(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? $v : '';
    }

    /**
     * Renders templates/admin/<template>.php inside the layout. Signed-in pages get the navigation
     * and pending flash messages. Every template receives $ui (for url() and csrf()).
     */
    public function page(string $title, string $template, array $vars = [], int $status = 200): never
    {
        $nav = $flash = $me = '';
        if ($this->session->valid()) {
            $nav = View::render('admin/nav', ['ui' => $this]);
            $me = View::render('admin/me', ['ui' => $this]);
            $flash = View::render('admin/flash', ['flash' => $this->session->takeFlash()]);
            if ($this->isAdmin() && !$this->isPost() && $template !== 'updates') { // that page says it itself
                try {
                    $new = (new \AnyMailMcp\UpdateCheck($this->cfg))->available();
                    $flash = ($new !== null ? View::render('admin/update', ['ui' => $this, 'new' => $new]) : '') . $flash;
                } catch (\Throwable) {
                    // never break a page because of the update check
                }
            }
        }
        $body = $flash . View::render('admin/' . $template, $vars + ['ui' => $this]);
        Http::html(Page::render($title, $body, true, $nav, $me), $status);
    }

    public function message(string $title, string $text, int $status = 200): never
    {
        $this->page($title, 'message', ['text' => $text], $status);
    }

    /** Hidden CSRF field for forms of signed-in pages. */
    public function csrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . Http::e($this->session->csrf()) . '">';
    }
}
