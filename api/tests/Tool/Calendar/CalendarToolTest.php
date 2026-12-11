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

namespace App\Tests\Tool\Calendar;

use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Entity\Conversation;
use App\Entity\User;
use App\Http\GuardedFetcher;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use App\Tool\Calendar\CalendarTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class CalendarToolTest extends TestCase
{
    private function makeTool(): CalendarTool
    {
        // An empty ConversationContext has no owner → requireOwner() throws
        // "no user context", which lets us exercise argument validation without
        // performing any real HTTP request. CalendarFeedReader is final (cannot be
        // stubbed) but is never reached in these validation paths, so a real
        // instance with stubbed transport is enough.
        return new CalendarTool(
            new ConversationContext(),
            $this->createStub(CalendarRepository::class),
            new CalendarFeedReader(new GuardedFetcher($this->createStub(HttpClientInterface::class)), $this->createStub(LoggerInterface::class), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock())),
            new TurnStepCollector(new MockClock()),
            new MockClock('2026-10-08 12:00:00'),
        );
    }

    public function testTheCalendarsReadAreAttachedToTheOpenStep(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\nEND:VCALENDAR\r\n";
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));
        $calendars = [
            $this->withId((new Calendar())->setLabel('Perso')->setUrl('https://1.1.1.1/a.ics'), 4),
            $this->withId((new Calendar())->setLabel('Travail')->setUrl('https://1.1.1.1/b.ics'), 9),
        ];
        $repository = $this->createStub(CalendarRepository::class);
        $repository->method('findByOwner')->willReturn($calendars);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($ics));
        $recorder = new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock());
        $steps = new TurnStepCollector(new MockClock());
        $tool = new CalendarTool($context, $repository, new CalendarFeedReader(new GuardedFetcher($client), new NullLogger(), $recorder), $steps, new MockClock());

        $steps->begin(1, 1, 's');
        $steps->open('calendar_list_events', null);
        $tool->listEvents();
        $steps->close(true);

        self::assertSame([['type' => 'calendar', 'id' => 4], ['type' => 'calendar', 'id' => 9]], $steps->steps()[0]['sources']);

        $steps->begin(1, 1, 's');
        $steps->open('calendar_list_events', 'Travail');
        $tool->listEvents(calendar: 'travail');

        self::assertSame([['type' => 'calendar', 'id' => 9]], $steps->steps()[0]['sources']);
    }

    /**
     * @return array<string, mixed>
     */
    private function listFrom(string $ics, string $date, string $dateEnd = ''): array
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));
        $repository = $this->createStub(CalendarRepository::class);
        $repository->method('findByOwner')->willReturn([(new Calendar())->setLabel('Perso')->setUrl('https://1.1.1.1/a.ics')]);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($ics));
        $clock = new MockClock('2026-10-08 12:00:00');
        $recorder = new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), $clock);
        $tool = new CalendarTool($context, $repository, new CalendarFeedReader(new GuardedFetcher($client), new NullLogger(), $recorder), new TurnStepCollector($clock), $clock);

        return json_decode($tool->listEvents($date, $dateEnd), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function event(string $summary, string $start, string $end): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\nBEGIN:VEVENT\r\nUID:{$summary}\r\nSUMMARY:{$summary}\r\nDTSTART:{$start}\r\nDTEND:{$end}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    public function testRelativeKeywordsResolveAgainstTheClock(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\nEND:VCALENDAR\r\n";

        $result = $this->listFrom($ics, 'tomorrow');
        self::assertSame('2026-10-09', $result['date_start']);
        self::assertSame('2026-10-08', $result['today']);

        self::assertSame('2026-10-07', $this->listFrom($ics, 'yesterday')['date_start']);
        self::assertSame('2026-10-08', $this->listFrom($ics, 'today')['date_end']);
    }

    public function testTheDayWindowFollowsTheAppTimezone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            // 22:30Z on 7 Oct = 00:30 on 8 Oct in Paris (CEST); 22:30Z on 8 Oct = 00:30 on 9 Oct
            $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\n"
                ."BEGIN:VEVENT\r\nUID:a\r\nSUMMARY:night\r\nDTSTART:20261007T223000Z\r\nDTEND:20261007T231500Z\r\nEND:VEVENT\r\n"
                ."BEGIN:VEVENT\r\nUID:b\r\nSUMMARY:next-night\r\nDTSTART:20261008T223000Z\r\nDTEND:20261008T231500Z\r\nEND:VEVENT\r\n"
                ."END:VCALENDAR\r\n";

            $summaries = array_column($this->listFrom($ics, '2026-10-08')['events'], 'summary');
        } finally {
            date_default_timezone_set($previous);
        }

        self::assertSame(['night'], $summaries);
    }

    public function testAFarPastRangeIsFlagged(): void
    {
        $ics = $this->event('old', '20241008T090000Z', '20241008T100000Z');

        $past = $this->listFrom($ics, '2024-10-08');
        self::assertSame(1, $past['total']);
        self::assertStringContainsString('today is 2026-10-08', $past['note']);

        self::assertArrayNotHasKey('note', $this->listFrom($ics, 'today'));
        self::assertArrayNotHasKey('note', $this->listFrom($ics, '2026-10-01'));
    }

    private function withId(Calendar $calendar, int $id): Calendar
    {
        (new \ReflectionProperty(Calendar::class, 'id'))->setValue($calendar, $id);

        return $calendar;
    }

    public function testToolHasSingleReadOnlyAction(): void
    {
        $reflection = new \ReflectionClass(CalendarTool::class);
        $attributes = $reflection->getAttributes(AsTool::class);

        $this->assertCount(1, $attributes);

        $names = array_map(static fn ($a) => $a->newInstance()->name, $attributes);
        $this->assertSame(['calendar_list_events'], $names);
    }

    public function testInvalidDateFormatThrowsInvalidArgumentException(): void
    {
        $tool = $this->makeTool();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid date format');

        $tool->listEvents('not-a-date');
    }

    public function testInvalidDateEndFormatThrows(): void
    {
        $tool = $this->makeTool();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid date format');

        $tool->listEvents('2025-06-15', 'not-a-date');
    }

    public function testValidDateIsAcceptedBeforeCalendarLookup(): void
    {
        $tool = $this->makeTool();

        // "today" and a valid YYYY-MM-DD must pass date parsing; the only failure
        // allowed here is the missing user/calendar context (RuntimeException).
        foreach (['today', '2025-06-15'] as $date) {
            try {
                $tool->listEvents($date);
                $this->fail('Expected a RuntimeException due to missing calendar context.');
            } catch (\InvalidArgumentException $e) {
                $this->fail(\sprintf('Should not throw InvalidArgumentException for "%s": %s', $date, $e->getMessage()));
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('context', $e->getMessage());
            }
        }
    }

    public function testExposesIncludeCancelledParameterDefaultingToFalse(): void
    {
        $reflection = new \ReflectionMethod(CalendarTool::class, 'listEvents');
        $parameter = $reflection->getParameters()[3] ?? null;

        $this->assertNotNull($parameter);
        $this->assertSame('include_cancelled', $parameter->getName());
        $this->assertSame('bool', (string) $parameter->getType());
        $this->assertTrue($parameter->isDefaultValueAvailable());
        $this->assertFalse($parameter->getDefaultValue());
    }
}
