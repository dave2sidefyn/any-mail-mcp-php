<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Texts the server itself writes into e-mails. Tool descriptions stay English (model-facing). */
final class I18n
{
    public const LANGUAGES = ['en', 'de'];

    private const TEXT = [
        'en' => [
            'invite.accept' => 'Accepted',
            'invite.decline' => 'Declined',
            'invite.tentative' => 'Tentative',
            'event.when' => 'When',
            'event.changed' => 'Changed',
            'event.cancelled' => 'Cancelled',
            'event.where' => 'Where',
            'quote.header' => '--- Original message ---',
            'quote.from' => 'From',
            'quote.date' => 'Date',
            'quote.subject' => 'Subject',
            'quote.wrote' => 'On %1$s at %2$s, %3$s wrote:',
            'quote.wrote_undated' => '%s wrote:',
            'quote.date_format' => 'j M Y',
            'reply.prefix' => 'Re: ',
            'forward.prefix' => 'Fwd: ',
            'signature.closing' => 'Kind regards',
        ],
        'de' => [
            'invite.accept' => 'Zugesagt',
            'invite.decline' => 'Abgesagt',
            'invite.tentative' => 'Mit Vorbehalt',
            'event.when' => 'Wann',
            'event.changed' => 'Geändert',
            'event.cancelled' => 'Abgesagt',
            'event.where' => 'Wo',
            'quote.header' => '--- Ursprüngliche Nachricht ---',
            'quote.from' => 'Von',
            'quote.date' => 'Datum',
            'quote.subject' => 'Betreff',
            'quote.wrote' => 'Am %1$s um %2$s Uhr schrieb %3$s:',
            'quote.wrote_undated' => '%s schrieb:',
            'quote.date_format' => 'd.m.Y',
            'reply.prefix' => 'Re: ',
            'forward.prefix' => 'WG: ',
            'signature.closing' => 'Freundliche Grüsse',
        ],
    ];

    public static function t(string $lang, string $key): string
    {
        return self::TEXT[$lang][$key] ?? self::TEXT['en'][$key] ?? $key;
    }
}
