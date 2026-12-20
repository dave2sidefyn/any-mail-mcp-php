<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\Invite;
use AnyMailMcp\Mail\Mime;
use AnyMailMcp\Mail\SendGuard;
use AnyMailMcp\UserError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InviteTest extends TestCase
{
    public function testAllDayEndIsExclusiveInTheCalendarButNotInTheText(): void
    {
        $e = Invite::event(['start' => '2027-03-30', 'end' => '2027-03-31']);
        $this->assertSame([';VALUE=DATE:20270330', ';VALUE=DATE:20270401', '2027-03-30 – 2027-03-31'], [$e['start'], $e['end'], $e['when']]);
        $this->assertSame('2027-03-30', Invite::event(['start' => '2027-03-30', 'end' => '2027-03-30'])['when']);
    }

    public function testSummerTimeIsConvertedToUtc(): void
    {
        $e = Invite::event(['start' => '2027-07-01T23:30', 'end' => '2027-07-02T00:30', 'timezone' => 'Europe/Zurich']);
        $this->assertSame([':20270701T213000Z', ':20270701T223000Z', '2027-07-01 23:30 – 2027-07-02 00:30 (Europe/Zurich)'], [$e['start'], $e['end'], $e['when']]);
    }

    public static function invalid(): array
    {
        $t = ['start' => '2027-01-15T14:00', 'end' => '2027-01-15T15:00', 'timezone' => 'Europe/Zurich'];
        return [
            'empty' => [[]],
            'no time zone' => [['timezone' => null] + $t],
            'unknown time zone' => [['timezone' => 'Mars/Base'] + $t],
            'end before start' => [['end' => '2027-01-15T13:00'] + $t],
            'no duration' => [['end' => '2027-01-15T14:00'] + $t],
            'day does not exist' => [['start' => '2027-02-30', 'end' => '2027-03-01']],
            'hour skipped by summer time' => [['start' => '2027-03-28T02:30', 'end' => '2027-03-28T04:00'] + $t],
            'date and time mixed' => [['end' => '2027-01-16'] + $t],
            'unknown key' => [$t + ['rrule' => 'FREQ=DAILY']],
        ];
    }

    #[DataProvider('invalid')]
    public function testInvalidEventsAreRefused(array $event): void
    {
        $this->expectException(UserError::class);
        Invite::event(array_filter($event, fn ($v) => $v !== null));
    }

    public function testEventCanBeReadBackForAChange(): void
    {
        foreach ([['start' => '2027-03-28', 'end' => '2027-03-29', 'location' => ''],
                  ['start' => '2027-07-01T23:30', 'end' => '2027-07-02T00:30', 'timezone' => 'America/New_York', 'location' => 'A; B, C\\D']] as $args) {
            $ics = Invite::build(Invite::event($args) + ['title' => 'T', 'attendees' => ['b@example.test']], 'a@example.test', 'A');
            $this->assertSame($args, Invite::eventArgs(Invite::parse($ics)));
        }
        $this->assertNull(Invite::eventArgs(Invite::parse("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:x\r\nDTSTART:20270101T100000Z\r\nDTEND:20270101T110000Z\r\nEND:VEVENT\r\nEND:VCALENDAR")));
    }

    public function testValuesCannotAddCalendarLines(): void
    {
        $e = Invite::event(['start' => '2027-01-15', 'end' => '2027-01-15', 'location' => "Room\r\nATTENDEE:mailto:evil@example.com"]);
        $ics = Invite::build($e + ['title' => 'Title', 'attendees' => ['b@example.test']], 'a@example.test', "Al\"ice\r\nX:y");
        $this->assertSame(['b@example.test'], array_column(Invite::parse($ics)['attendees'], 'email'));
        $this->assertDoesNotMatchRegularExpression('/^(X:|ATTENDEE:)/m', $ics);
    }

    public function testApprovalShowsTextAndAttachment(): void
    {
        $raw = Mime::build('a@example.test', 'A', ['to' => ['b@example.test'], 'subject' => 'S', 'body' => 'When: 2027-01-15', 'calendar' => "BEGIN:VCALENDAR\r\n",
            'attachments' => [['name' => 'invite.ics', 'mime' => 'application/ics', 'data' => 'x']]]);
        $s = SendGuard::summarize($raw);
        $this->assertStringContainsString('When: 2027-01-15', $s['text']);
        $this->assertContains('invite.ics', array_column($s['attachments'], 'name'));
        $this->assertSame([], $s['warnings']);
    }
}
