<?php
declare(strict_types=1);

namespace AnyMailMcp\Admin;

use AnyMailMcp\UserError;
use AnyMailMcp\Users;

/**
 * Admins add people, choose their role, create invitation links and remove people. Mailbox access can be given here
 * only for mailboxes the admin owns – otherwise an admin could give it to themselves (see Accounts).
 */
final class People
{
    public function __construct(private readonly Ui $ui)
    {
    }

    public function handle(): never
    {
        $ui = $this->ui;
        $invite = null;
        $error = null;
        if ($ui->isPost()) {
            try {
                $invite = match ($ui->post('action')) {
                    'create' => $this->create(),
                    'update' => $this->update(),
                    'invite' => $this->link($ui->post('id'), $ui->users->newInvite($ui->post('id'))),
                    'remove' => $this->remove(),
                    'settings' => $this->settings(),
                    default => null,
                };
            } catch (UserError $e) {
                $error = $e->getMessage();
            }
            if ($invite === null && $error === null) {
                $ui->redirect('/admin/users');
            }
        }
        $ui->page('People', 'people', [
            'users' => $ui->users->all(), 'me' => $ui->userId(), 'mailboxes' => array_keys($ui->ownedAccounts()),
            'invite' => $invite, 'error' => $error,
            'allowUserMailboxes' => $ui->cfg->get('allow_user_mailboxes') === true, 'maxMailboxes' => $ui->maxMailboxesPerUser(),
        ], $error ? 400 : 200);
    }

    /** @return array{name: string, url: string} */
    private function create(): array
    {
        $login = strtolower(trim($this->ui->post('login')));
        if ($problem = Users::loginProblem($login)) {
            throw new UserError($problem);
        }
        [$id, $token] = $this->ui->users->create($this->ui->post('name'), $login, $this->ui->post('role'), $this->mailboxes());
        return $this->link($id, (string) $token);
    }

    private function update(): ?array
    {
        $id = $this->ui->post('id');
        $role = $this->ui->post('role');
        if ($id === $this->ui->userId() && $role !== 'admin') {
            throw new UserError('You cannot take away your own admin role. Ask another admin.');
        }
        $current = $this->ui->users->get($id)['mailboxes'] ?? [];
        $notMine = array_diff($current, array_keys($this->ui->ownedAccounts())); // left as they are
        $this->ui->users->update($id, ['role' => in_array($role, Users::ROLES, true) ? $role : 'user',
            'mailboxes' => array_merge($notMine, $this->mailboxes())]);
        $this->ui->session->flash('ok', 'Saved. Mailbox changes apply right away, also in connected apps.');
        return null;
    }

    /** Whether people who are not admins may add mailboxes of their own, and how many each. */
    private function settings(): ?array
    {
        $this->ui->cfg->set('allow_user_mailboxes', isset($_POST['allow_user_mailboxes']));
        $this->ui->cfg->set('max_mailboxes_per_user', max(1, min(100, (int) $this->ui->post('max_mailboxes_per_user'))));
        $this->ui->cfg->save();
        $this->ui->session->flash('ok', 'Saved.');
        return null;
    }

    private function remove(): ?array
    {
        $id = $this->ui->post('id');
        if ($id === $this->ui->userId()) {
            throw new UserError('You cannot remove yourself.');
        }
        $name = $this->ui->users->get($id)['name'] ?? '';
        $this->ui->users->remove($id);
        $this->ui->session->endAll($id);
        $this->ui->oauth->revokeUser($id);
        $this->ui->session->flash('ok', 'Removed ' . $name . '. Their apps lost access immediately.');
        return null;
    }

    /** @return array{name: string, url: string} */
    private function link(string $id, string $token): array
    {
        return ['name' => $this->ui->users->get($id)['name'] ?? '', 'url' => $this->ui->url('/invite?t=' . $token)];
    }

    /** @return list<string> posted mailbox addresses that the signed-in admin owns */
    private function mailboxes(): array
    {
        $posted = is_array($_POST['mailboxes'] ?? null) ? array_keys($_POST['mailboxes']) : [];
        return array_values(array_intersect(array_map('strval', $posted), array_keys($this->ui->ownedAccounts())));
    }
}
