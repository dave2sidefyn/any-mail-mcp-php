<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\I18n;
use AnyMailMcp\UserError;

/** Answers calendar invitations found in a message (iMIP REPLY), and changes or cancels the ones sent from here. */
final class Invites
{
    public function __construct(private readonly MailService $mail, private readonly Outbox $outbox)
    {
    }

    public function respond(array $acc, string $folder, int $uid, string $response, ?string $comment, bool $send): array
    {
        $map = ['accept' => 'ACCEPTED', 'decline' => 'DECLINED', 'tentative' => 'TENTATIVE'];
        if (!isset($map[$response])) {
            throw new UserError('response must be accept, decline or tentative');
        }
        if ($send) {
            Account::requirePermission($acc, 'send', 'Sending');
        }
        $im = $this->mail->imap($acc);
        $m = $im->fetch($folder, $uid);
        $inv = self::find($im, $folder, $uid, $im->body($m));
        if ($inv === null) {
            throw new UserError('No calendar invitation found in this message');
        }
        if ($inv['method'] !== 'REQUEST') {
            throw new UserError('This message is a calendar ' . ($inv['method'] ?: 'object') . ', not an invitation (REQUEST)');
        }
        $org = $inv['organizer'];
        if (!filter_var($org, FILTER_VALIDATE_EMAIL)) {
            $org = (string) (($m->replyTo() ?? $m->from())?->email() ?? '');
        }
        $org = Mime::address($org);
        $verb = I18n::t($acc['language'], 'invite.' . $response);
        $c = [
            'to' => [$org], 'cc' => [], 'bcc' => [],
            'subject' => $verb . ': ' . $inv['summary'],
            'body' => $verb . ': ' . $inv['summary'] . ($comment ? "\n\n" . $comment : ''),
            'html' => null,
            'attachments' => [['name' => 'invite.ics', 'mime' => 'text/calendar; method=REPLY; charset=UTF-8',
                'data' => Invite::reply($inv, $acc['email'], $map[$response], $comment)]],
        ];
        $out = ['invite' => Invite::public($inv), 'response' => $map[$response], 'organizer' => $org];
        if ($send) {
            return $out + $this->outbox->sendMessage($acc, $c);
        }
        return $out + $this->outbox->saveDraft($acc, $c) + ['note' => 'Saved as a draft. Call again with send true (after the user approved) to send it.'];
    }

    /**
     * Sends a new version of an invitation, or its cancellation, to everyone invited.
     * @param array $args start, end, timezone, location, subject, add_attendees, cancel, body, signature, send
     */
    public function update(array $acc, string $folder, int $uid, array $args): array
    {
        $cancel = ($args['cancel'] ?? false) === true;
        $send = ($args['send'] ?? false) === true;
        $changes = array_intersect_key($args, array_flip(['start', 'end', 'timezone', 'location', 'subject', 'add_attendees']));
        if ($cancel === ($changes !== [])) {
            throw new UserError('Give either cancel true, or what changes: start and end, timezone, location, subject, add_attendees');
        }
        if ($send) {
            Account::requirePermission($acc, 'send', 'Sending');
        }
        $im = $this->mail->imap($acc);
        $m = $im->fetch($folder, $uid);
        $inv = self::find($im, $folder, $uid, $im->body($m));
        if ($inv === null) {
            throw new UserError('No calendar invitation found in this message');
        }
        $old = Invite::eventArgs($inv);
        if ($old === null || strcasecmp($inv['organizer'], $acc['email']) !== 0) {
            throw new UserError('Only invitations sent from this account with save_draft or send_message can be changed here; change others in the calendar they were made in');
        }
        if ($inv['method'] !== 'REQUEST') {
            throw new UserError($inv['method'] === 'CANCEL' ? 'This invitation is cancelled already; send a new one instead' : 'This message is an answer to an invitation, not the invitation');
        }
        if (isset($changes['start']) !== isset($changes['end'])) {
            throw new UserError('Give start and end together');
        }
        $new = array_intersect_key($changes, array_flip(['start', 'end', 'timezone', 'location'])) + $old;
        if (isset($changes['start']) && !str_contains($changes['start'], 'T') && !isset($changes['timezone'])) {
            unset($new['timezone']); // becomes an all-day event
        }
        $title = trim((string) ($changes['subject'] ?? '')) ?: $inv['summary'];
        $attendees = array_merge(array_column($inv['attendees'], 'email'), Mime::addressList($changes['add_attendees'] ?? null, 'add_attendees'));
        $h = Mime::parseHeaders($im->rawHeader($m));
        $c = $this->outbox->compose($acc, [
            'to' => $attendees,
            'subject' => I18n::t($acc['language'], $cancel ? 'event.cancelled' : 'event.changed') . ': ' . $title,
            'body' => (string) ($args['body'] ?? ''),
            'signature' => $args['signature'] ?? true,
        ], true, Invite::event($new) + ['title' => $title, 'attendees' => $attendees, 'uid' => $inv['uid'],
            'sequence' => Invite::nextSequence($inv), 'method' => $cancel ? 'CANCEL' : 'REQUEST']);
        $ids = Mime::messageIds($h['message-id'] ?? '');
        if (count($ids) === 1) {
            $c['in_reply_to'] = $ids[0];
            $c['references'] = array_slice(array_values(array_unique(array_merge(Mime::messageIds($h['references'] ?? ''), $ids))), -30);
        }
        return ['invitation' => $cancel ? 'cancelled' : 'changed', 'attendees' => $c['to']]
            + ($send ? $this->outbox->sendMessage($acc, $c) : $this->outbox->saveDraft($acc, $c)
                + ['note' => 'Saved as a draft: nobody has been told yet. Send it with send_draft after the user approved it.']);
    }

    /** Parsed invitation from the message body or an .ics attachment, or null. */
    public static function find(Imap $im, string $folder, int $uid, array $body): ?array
    {
        if ($body['calendar'] !== '' && ($i = Invite::parse($body['calendar']))) {
            return $i;
        }
        foreach ($body['attachments'] as $att) {
            if (preg_match('/\.ics$/i', $att['name']) || str_starts_with($att['mime_type'], 'text/calendar')) {
                $p = $im->part($folder, $uid, $att['section'], 2_000_000);
                if ($i = Invite::parse($p['data'])) {
                    return $i;
                }
            }
        }
        return null;
    }
}
