<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Schedule\Trigger;

use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Http\GuardedFetcher;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use App\Schedule\Trigger\CalendarTrigger;
use App\Schedule\Trigger\TriggerSourceMissingException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CalendarTriggerTest extends TestCase
{
    private string $ics = '';

    private bool $down = false;

    private function trigger(?Calendar $calendar = null): CalendarTrigger
    {
        $client = new MockHttpClient(fn (): MockResponse => $this->down
            ? new MockResponse('', ['http_code' => 500])
            : new MockResponse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\n".$this->ics."END:VCALENDAR\r\n", ['response_headers' => ['content-type' => 'text/calendar']]));

        $calendar ??= $this->calendar(1);
        $repository = $this->createStub(CalendarRepository::class);
        $repository->method('findByOwner')->willReturn([$calendar]);

        $reader = new CalendarFeedReader(new GuardedFetcher($client), new NullLogger(), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock()));

        return new CalendarTrigger($repository, $reader, new NullLogger());
    }

    private function calendar(int $id): Calendar
    {
        $calendar = (new Calendar())->setLabel('Work')->setUrl('https://1.1.1.1/cal.ics');
        (new \ReflectionProperty(Calendar::class, 'id'))->setValue($calendar, $id);

        return $calendar;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function task(array $config = ['minutes_before' => 20]): ScheduledTask
    {
        return (new ScheduledTask())->setOwner(new User())->setTriggerType(TaskTrigger::CALENDAR)->setTriggerConfig($config);
    }

    private function event(string $uid, string $summary, \DateTimeImmutable $start, string $extra = ''): string
    {
        $utc = new \DateTimeZone('UTC');

        return \sprintf("BEGIN:VEVENT\r\nUID:%s\r\nSUMMARY:%s\r\nDTSTART:%s\r\nDTEND:%s\r\n%sEND:VEVENT\r\n", $uid, $summary, $start->setTimezone($utc)->format('Ymd\THis\Z'), $start->modify('+1 hour')->setTimezone($utc)->format('Ymd\THis\Z'), $extra);
    }

    private function pass(CalendarTrigger $trigger, ScheduledTask $task, \DateTimeImmutable $now): ?string
    {
        $poll = $trigger->poll($task, $now);
        $task->setTriggerCursor($poll->cursor);

        return $poll->payload;
    }

    public function testAnEventIsAnnouncedOnceWhenItEntersTheLeadTime(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $this->ics = $this->event('a', 'Standup', $now->modify('+22 minutes'), "LOCATION:Room 4\r\n");
        $task = $this->task();
        $trigger = $this->trigger();

        $payload = (string) $this->pass($trigger, $task, $now);

        self::assertStringContainsString('[Work] Standup', $payload);
        self::assertStringContainsString('in 22 min', $payload);
        self::assertStringContainsString('Location: Room 4', $payload);
        self::assertNull($this->pass($trigger, $task, $now->modify('+1 minute')));
        self::assertNull($this->pass($trigger, $task, $now->modify('+5 minutes')));
    }

    public function testAnEventFurtherAwayWaitsForItsPass(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $this->ics = $this->event('a', 'Review', $now->modify('+38 minutes'));
        $task = $this->task();
        $trigger = $this->trigger();

        self::assertNull($this->pass($trigger, $task, $now));
        self::assertNull($this->pass($trigger, $task, $now->modify('+10 minutes')));
        self::assertStringContainsString('Review', (string) $this->pass($trigger, $task, $now->modify('+15 minutes')));
    }

    public function testEventsOfOneWindowAreGroupedInStartOrder(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $this->ics = $this->event('b', 'Second', $now->modify('+24 minutes')).$this->event('a', 'First', $now->modify('+21 minutes'));

        $payload = (string) $this->pass($this->trigger(), $this->task(), $now);

        self::assertLessThan(strpos($payload, 'Second'), strpos($payload, 'First'));
    }

    public function testAMissedPassIsCaughtUpButAStartedEventIsNot(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task, $now);

        $later = $now->modify('+1 hour');
        $this->ics = $this->event('gone', 'Already started', $later->modify('-10 minutes')).$this->event('soon', 'Skipped window', $later->modify('+5 minutes'));
        $payload = (string) $this->pass($trigger, $task, $later);

        self::assertStringContainsString('Skipped window', $payload);
        self::assertStringNotContainsString('Already started', $payload);
    }

    public function testAllDayEventsAndUnmatchedKeywordsAreIgnored(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $this->ics = "BEGIN:VEVENT\r\nUID:d\r\nSUMMARY:Holiday\r\nDTSTART;VALUE=DATE:20261210\r\nDTEND;VALUE=DATE:20261211\r\nEND:VEVENT\r\n"
            .$this->event('a', 'Lunch', $now->modify('+21 minutes'))
            .$this->event('b', 'Client call', $now->modify('+22 minutes'));

        $payload = (string) $this->pass($this->trigger(), $this->task(['minutes_before' => 20, 'keywords' => ['client']]), $now);

        self::assertStringContainsString('Client call', $payload);
        self::assertStringNotContainsString('Lunch', $payload);
        self::assertStringNotContainsString('Holiday', $payload);
    }

    public function testACalendarThatFailsIsReadAgainFromWhereItStopped(): void
    {
        $now = new \DateTimeImmutable('2026-12-10T09:00:00+00:00');
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task, $now);
        $cursor = $task->getTriggerCursor();

        $this->down = true;
        $this->ics = $this->event('a', 'Standup', $now->modify('+27 minutes'));
        self::assertNull($this->pass($trigger, $task, $now->modify('+5 minutes')));
        self::assertSame($cursor, $task->getTriggerCursor());

        $this->down = false;
        self::assertStringContainsString('Standup', (string) $this->pass($trigger, $task, $now->modify('+10 minutes')));
    }

    public function testADeletedCalendarIsReported(): void
    {
        $this->expectException(TriggerSourceMissingException::class);

        $this->trigger()->poll($this->task(['calendar_id' => 9, 'minutes_before' => 20]), new \DateTimeImmutable());
    }
}
