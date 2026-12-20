<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\UserError;

/** iCalendar (RFC 5545) invitation parsing, and REQUEST, CANCEL and REPLY generation (RFC 5546). */
final class Invite
{
    /** @return array|null public fields plus "_raw", "_tz", "_attendees" for building a reply */
    public static function parse(string $ics): ?array
    {
        $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $ics) ?? '') ?: [];
        $cal = [];
        $ev = null;
        $done = false;
        $tz = [];
        $inTz = false;
        $cur = [];
        foreach ($lines as $l) {
            if ($l === 'BEGIN:VTIMEZONE') {
                $inTz = true;
                $cur = [];
            }
            if ($inTz) {
                $cur[] = $l;
                if ($l === 'END:VTIMEZONE') {
                    $tz[] = implode("\r\n", $cur);
                    $inTz = false;
                }
                continue;
            }
            if ($l === 'BEGIN:VEVENT' && !$done) {
                $ev = ['raw' => [], 'attendees' => []];
                continue;
            }
            if ($l === 'END:VEVENT' && $ev !== null) {
                $done = true;
                continue;
            }
            if (!preg_match('/^([A-Z0-9-]+)((?:;[^:]*)?):(.*)$/s', $l, $m)) {
                continue;
            }
            [, $k, $params, $v] = $m;
            if ($ev !== null && !$done) {
                if ($k === 'ATTENDEE') {
                    preg_match('/PARTSTAT=([A-Z-]+)/i', $params, $ps);
                    preg_match('/CN="?([^";:]+)"?/i', $params, $cn);
                    $ev['attendees'][] = ['email' => preg_replace('/^mailto:/i', '', $v), 'name' => $cn[1] ?? null,
                        'status' => strtoupper($ps[1] ?? 'NEEDS-ACTION')];
                    continue;
                }
                $ev['raw'][$k] ??= $l;
                $ev[$k] ??= $v;
            } elseif ($ev === null) {
                $cal[$k] ??= $v;
            }
        }
        if ($ev === null || empty($ev['UID'])) {
            return null;
        }
        $unesc = fn ($s) => str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], (string) $s);
        return [
            'method' => strtoupper($cal['METHOD'] ?? ''),
            'uid' => $ev['UID'],
            'summary' => $unesc($ev['SUMMARY'] ?? ''),
            'start' => $ev['DTSTART'] ?? null,
            'end' => $ev['DTEND'] ?? null,
            'location' => $unesc($ev['LOCATION'] ?? ''),
            'organizer' => preg_replace('/^mailto:/i', '', (string) ($ev['ORGANIZER'] ?? '')),
            'sequence' => (int) ($ev['SEQUENCE'] ?? 0),
            'attendees' => $ev['attendees'],
            '_raw' => $ev['raw'],
            '_tz' => $tz,
        ];
    }

    public static function public(?array $i): ?array
    {
        return $i === null ? null : array_filter($i, fn ($k) => $k[0] !== '_', ARRAY_FILTER_USE_KEY);
    }

    /** METHOD:REPLY with the attendee's PARTSTAT (ACCEPTED, DECLINED, TENTATIVE). */
    public static function reply(array $inv, string $attendee, string $partstat, ?string $comment): string
    {
        $cn = null;
        foreach ($inv['attendees'] as $at) {
            if (strcasecmp($at['email'], $attendee) === 0) {
                $cn = $at['name'];
            }
        }
        $ics = ['BEGIN:VCALENDAR', 'PRODID:-//any-mail-mcp-php//EN', 'VERSION:2.0', 'METHOD:REPLY'];
        foreach ($inv['_tz'] as $tz) {
            $ics[] = $tz;
        }
        $ics[] = 'BEGIN:VEVENT';
        foreach (['UID', 'SEQUENCE', 'DTSTART', 'DTEND', 'DURATION', 'RECURRENCE-ID', 'SUMMARY', 'ORGANIZER'] as $k) {
            if (isset($inv['_raw'][$k])) {
                $ics[] = self::fold($inv['_raw'][$k]);
            }
        }
        $ics[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        $ics[] = self::fold('ATTENDEE;PARTSTAT=' . $partstat . ($cn ? ';CN="' . str_replace('"', '', $cn) . '"' : '') . ':mailto:' . $attendee);
        if ($comment !== null && $comment !== '') {
            $ics[] = self::fold('COMMENT:' . self::escape($comment));
        }
        $ics[] = 'END:VEVENT';
        $ics[] = 'END:VCALENDAR';
        return implode("\r\n", $ics) . "\r\n";
    }

    /** Marks invitations made here and keeps their time zone (the times are in UTC); "DATE" for all-day events. */
    private const ZONE = 'X-ANY-MAIL-MCP-TIMEZONE';

    /**
     * Checks the event argument of the compose tools.
     * @return array{start: string, end: string, zone: string, when: string, location: string} start/end as iCalendar property suffix
     */
    public static function event(array $a): array
    {
        foreach ($a as $k => $v) {
            if (!in_array($k, ['start', 'end', 'timezone', 'location'], true)) {
                throw new UserError('Unknown argument for event: ' . $k);
            }
            if (!is_string($v) || strlen($v) > 1000) {
                throw new UserError('Invalid value for event.' . $k . ' (expected string)');
            }
        }
        $allDay = preg_match('/^\d{4}-\d\d-\d\d$/D', $a['start'] ?? '') === 1;
        $zone = new \DateTimeZone('UTC');
        if (!$allDay) {
            if (!in_array($a['timezone'] ?? '', \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                throw new UserError('event.timezone must be an IANA time zone like Europe/Zurich');
            }
            $zone = new \DateTimeZone($a['timezone']);
        }
        $format = $allDay ? 'Y-m-d' : 'Y-m-d\TH:i';
        $at = [];
        foreach (['start', 'end'] as $k) {
            $d = \DateTimeImmutable::createFromFormat('!' . $format, $a[$k] ?? '', $zone);
            if ($d === false || $d->format($format) !== $a[$k]) {
                throw new UserError('event.' . $k . ' must be a valid local time like 2026-01-31T14:00, or a date like 2026-01-31 for all-day (start and end alike)');
            }
            $at[$k] = $d;
        }
        if ($at['end'] < $at['start'] || (!$allDay && $at['end'] == $at['start'])) {
            throw new UserError('event.end must be after event.start');
        }
        $sameDay = $at['start']->format('Y-m-d') === $at['end']->format('Y-m-d');
        $utc = new \DateTimeZone('UTC');
        return [
            // The end date of all-day events is exclusive in iCalendar. Times are written in UTC, so no VTIMEZONE is needed.
            'start' => $allDay ? ';VALUE=DATE:' . $at['start']->format('Ymd') : ':' . $at['start']->setTimezone($utc)->format('Ymd\THis\Z'),
            'end' => $allDay ? ';VALUE=DATE:' . $at['end']->modify('+1 day')->format('Ymd') : ':' . $at['end']->setTimezone($utc)->format('Ymd\THis\Z'),
            'when' => str_replace('T', ' ', $a['start']) . match (true) {
                $allDay && $sameDay => '',
                $sameDay => '–' . $at['end']->format('H:i'),
                default => ' – ' . str_replace('T', ' ', $a['end']),
            } . ($allDay ? '' : ' (' . $a['timezone'] . ')'),
            'zone' => $allDay ? 'DATE' : $a['timezone'],
            'location' => trim($a['location'] ?? ''),
        ];
    }

    /** The event argument that a parsed invitation was made from, or null if it was not made here. */
    public static function eventArgs(array $inv): ?array
    {
        $zone = substr((string) strstr($inv['_raw'][self::ZONE] ?? '', ':'), 1);
        if ($zone === '' || !isset($inv['start'], $inv['end'])) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        try {
            if ($zone === 'DATE') {
                $args = ['start' => (new \DateTimeImmutable($inv['start'], $utc))->format('Y-m-d'),
                    'end' => (new \DateTimeImmutable($inv['end'], $utc))->modify('-1 day')->format('Y-m-d')];
            } else {
                $local = fn (string $t) => (new \DateTimeImmutable($t, $utc))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d\TH:i');
                $args = ['start' => $local($inv['start']), 'end' => $local($inv['end']), 'timezone' => $zone];
            }
        } catch (\Exception) {
            return null;
        }
        return $args + ['location' => $inv['location']];
    }

    /** Number for a change: always higher than any earlier version, even when an older copy of the invitation was used. */
    public static function nextSequence(array $inv): int
    {
        return max($inv['sequence'] + 1, time() - 1767225600); // seconds since 2026, fits 32 bits
    }

    /**
     * METHOD:REQUEST, or CANCEL, for a checked event (see event()).
     * @param array $event plus title, attendees; for changes also method, uid, sequence
     */
    public static function build(array $event, string $organizer, string $name): string
    {
        $method = $event['method'] ?? 'REQUEST';
        $ics = ['BEGIN:VCALENDAR', 'PRODID:-//any-mail-mcp-php//EN', 'VERSION:2.0', 'CALSCALE:GREGORIAN', 'METHOD:' . $method, 'BEGIN:VEVENT',
            self::fold('UID:' . ($event['uid'] ?? bin2hex(random_bytes(16)) . '@' . substr((string) strrchr($organizer, '@'), 1))),
            'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'SEQUENCE:' . ($event['sequence'] ?? 0),
            'STATUS:' . ($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED'), 'DTSTART' . $event['start'], 'DTEND' . $event['end'], self::ZONE . ':' . $event['zone'],
            self::fold('SUMMARY:' . self::escape($event['title']))];
        if ($event['location'] !== '') {
            $ics[] = self::fold('LOCATION:' . self::escape($event['location']));
        }
        $cn = trim(preg_replace('/["\x00-\x1f]/', '', $name) ?? '');
        $ics[] = self::fold('ORGANIZER' . ($cn !== '' ? ';CN="' . $cn . '"' : '') . ':mailto:' . $organizer);
        foreach (array_unique(array_map('strtolower', $event['attendees'])) as $email) {
            $ics[] = self::fold('ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:' . $email);
        }
        return implode("\r\n", $ics) . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', ''], $text);
    }

    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 74) {
            $cut = mb_strcut($line, 0, 74, 'UTF-8');
            $out .= $cut . "\r\n ";
            $line = substr($line, strlen($cut));
        }
        return $out . $line;
    }
}
