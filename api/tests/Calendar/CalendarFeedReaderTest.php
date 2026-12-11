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

namespace App\Tests\Calendar;

use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CalendarFeedReaderTest extends TestCase
{
    private function reader(string $body, int $status = 200, ?LoggerInterface $logger = null, bool $publicOnly = false): CalendarFeedReader
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => 'text/calendar']]));

        return new CalendarFeedReader(
            new GuardedFetcher($publicOnly ? new NoPrivateNetworkHttpClient($client) : $client),
            $logger ?? new NullLogger(),
            new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock()),
        );
    }

    private function calendar(): Calendar
    {
        return (new Calendar())
            ->setLabel('Test')
            ->setUrl('https://1.1.1.1/feed.ics');
    }

    private function feed(string $vevents, string $headers = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\n".$headers.$vevents."END:VCALENDAR\r\n";
    }

    private function ownerFeed(string $vevents): string
    {
        return $this->feed($vevents, "X-WR-CALNAME:owner@example.com\r\n");
    }

    private function attendee(string $address, string $partstat): string
    {
        return "ATTENDEE;CUTYPE=INDIVIDUAL;PARTSTAT={$partstat};CN={$address}:mailto:{$address}\r\n";
    }

    public function testAReadStampsTheNumberOfEventsOnTheCalendar(): void
    {
        $calendar = $this->calendar();
        $body = $this->feed("BEGIN:VEVENT\r\nUID:a\r\nDTSTART:20260101T100000Z\r\nSUMMARY:A\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:b\r\nDTSTART:20260102T100000Z\r\nSUMMARY:B\r\nEND:VEVENT\r\n");

        $this->reader($body)->validate($calendar);

        self::assertNull($calendar->getLastError());
        self::assertSame(2, $calendar->getItemCount());
        self::assertNotNull($calendar->getLastCheckedAt());
    }

    public function testAnHttpErrorIsStampedWithItsStatus(): void
    {
        $calendar = $this->calendar();

        try {
            $this->reader('nope', 404)->validate($calendar);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException $e) {
            self::assertSame('HTTP 404', $e->getReason());
        }

        self::assertSame('HTTP 404', $calendar->getLastError());
    }

    public function testATransportFailureIsLoggedWithoutTheSecretFeedUrl(): void
    {
        $logger = new RecordingLogger();
        $calendar = $this->calendar()->setUrl('http://192.168.0.5/secret-token-123.ics');

        try {
            $this->reader('x', 200, $logger)->validate($calendar);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException) {
        }

        self::assertCount(1, $logger->at('warning'));
        self::assertSame('192.168.0.5', $logger->records[0]['context']['host']);
        self::assertStringNotContainsString('secret-token-123', $logger->dump());
    }

    public function testAnUnexpectedStatusIsLogged(): void
    {
        $logger = new RecordingLogger();

        try {
            $this->reader('nope', 503, $logger)->validate($this->calendar());
        } catch (SourceFetchException) {
        }

        self::assertSame(503, $logger->records[0]['context']['status']);
    }

    public function testADocumentThatIsNotICalendarIsStamped(): void
    {
        $calendar = $this->calendar();

        try {
            $this->reader('<html></html>')->validate($calendar);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException $e) {
            self::assertSame('invalid_document', $e->getReason());
        }
    }

    public function testAPrivateAddressIsStampedAsBlocked(): void
    {
        $calendar = $this->calendar()->setUrl('http://192.168.0.5/cal.ics');

        try {
            $this->reader('x', publicOnly: true)->validate($calendar);
            self::fail('expected a SourceFetchException');
        } catch (SourceFetchException $e) {
            self::assertStringNotContainsString('cal.ics', $e->getMessage());
            self::assertSame('blocked_address', $e->getReason());
        }
    }

    public function testReturnsSimpleEventInsideWindow(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Standup\r\n".
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(1, $events);
        $this->assertSame('Standup', $events[0]['summary']);
    }

    public function testAnAllDayEventDoesNotSpillOntoTheNextDay(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $body = $this->feed(
                "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Holiday\r\n".
                "DTSTART;VALUE=DATE:20260702\r\nDTEND;VALUE=DATE:20260703\r\nEND:VEVENT\r\n".
                "BEGIN:VEVENT\r\nUID:b@test\r\nSUMMARY:Weekly off\r\nRRULE:FREQ=WEEKLY;COUNT=2\r\n".
                "DTSTART;VALUE=DATE:20260702\r\nDTEND;VALUE=DATE:20260703\r\nEND:VEVENT\r\n"
            );
            $zone = new \DateTimeZone('Europe/Paris');
            $day = fn (string $date): array => $this->reader($body)->read(
                $this->calendar(),
                new \DateTimeImmutable($date.' 00:00:00', $zone),
                new \DateTimeImmutable($date.' 23:59:59', $zone),
            );

            $this->assertCount(2, $day('2026-07-02'));
            $this->assertCount(0, $day('2026-07-03'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    /**
     * A source feed mixes UTC-encoded ("Z") and TZID-encoded events for the same real calendar —
     * both must render with the same, app-wide offset instead of leaking whichever encoding the
     * source happened to use for that particular event.
     */
    public function testNormalizesMixedFeedOffsetsToTheAppTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $body = $this->feed(
                "BEGIN:VEVENT\r\nUID:utc@test\r\nSUMMARY:UTC-encoded\r\n".
                "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n".
                "BEGIN:VEVENT\r\nUID:local@test\r\nSUMMARY:TZID-encoded\r\n".
                "DTSTART;TZID=Europe/Paris:20260702T110000\r\nDTEND;TZID=Europe/Paris:20260702T113000\r\nEND:VEVENT\r\n"
            );

            $events = $this->reader($body)->read(
                $this->calendar(),
                new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
                new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
            );

            $this->assertCount(2, $events);
            foreach ($events as $event) {
                // 09:00 UTC and 11:00 Europe/Paris (CEST, UTC+2) are the same instant.
                $this->assertSame('2026-07-02T11:00:00+02:00', $event['start']);
            }
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testExpandsRecurringEventInstances(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:daily@test\r\nSUMMARY:Daily\r\n".
            "DTSTART:20260701T080000Z\r\nDTEND:20260701T083000Z\r\n".
            "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-07 23:59:59', new \DateTimeZone('UTC')),
        );

        // One instance per day across the 7-day window.
        $this->assertCount(7, $events);
        foreach ($events as $event) {
            $this->assertSame('Daily', $event['summary']);
        }
    }

    /**
     * A minutely-recurring event over a wide window would drive sabre's
     * VCalendar::expand() to clone hundreds of thousands of instances and exhaust
     * memory. The reader must bound both peak memory and the returned count.
     */
    public function testPathologicalRecurrenceStaysBounded(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:evil@test\r\nSUMMARY:Flood\r\n".
            "DTSTART:20260701T000000Z\r\nDTEND:20260701T000100Z\r\n".
            "RRULE:FREQ=MINUTELY\r\nEND:VEVENT\r\n"
        );

        $before = memory_get_usage();

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            // Deliberately a full year — gets clamped, and the per-event cap applies.
            new \DateTimeImmutable('2027-07-01 00:00:00', new \DateTimeZone('UTC')),
        );

        $this->assertLessThanOrEqual(750, \count($events));
        // Peak allocation for the whole read must stay well under the worker ceiling.
        $this->assertLessThan(64 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testExcludesCancelledEventByDefault(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Cancelled meeting\r\nSTATUS:CANCELLED\r\n".
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(0, $events);
    }

    public function testIncludesCancelledEventWhenRequested(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Cancelled meeting\r\nSTATUS:CANCELLED\r\n".
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
            includeCancelled: true,
        );

        $this->assertCount(1, $events);
        $this->assertSame('cancelled', $events[0]['status']);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function statusProvider(): iterable
    {
        yield 'confirmed' => ['CONFIRMED', 'confirmed'];
        yield 'tentative' => ['TENTATIVE', 'tentative'];
        yield 'absent' => [null, null];
    }

    #[DataProvider('statusProvider')]
    public function testExposesStatusField(?string $status, ?string $expected): void
    {
        $statusLine = null !== $status ? "STATUS:{$status}\r\n" : '';
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Standup\r\n{$statusLine}".
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(1, $events);
        $this->assertSame($expected, $events[0]['status']);
    }

    public function testExcludesCancelledOccurrenceFromRecurringSeries(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:daily@test\r\nSUMMARY:Daily\r\n".
            "DTSTART:20260701T080000Z\r\nDTEND:20260701T083000Z\r\n".
            "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n".
            "BEGIN:VEVENT\r\nUID:daily@test\r\nSUMMARY:Daily\r\nSTATUS:CANCELLED\r\n".
            "RECURRENCE-ID:20260703T080000Z\r\n".
            "DTSTART:20260703T080000Z\r\nDTEND:20260703T083000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-07 23:59:59', new \DateTimeZone('UTC')),
        );

        // 7 days minus the single cancelled occurrence on the 3rd.
        $this->assertCount(6, $events);
        foreach ($events as $event) {
            $this->assertNotSame('2026-07-03T08:00:00+00:00', $event['start']);
        }
    }

    public function testExcludesAnEventTheOwnerDeclined(): void
    {
        $body = $this->ownerFeed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Declined\r\nSTATUS:CONFIRMED\r\n".
            $this->attendee('owner@example.com', 'DECLINED').
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );
        $from = new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC'));

        $this->assertCount(0, $this->reader($body)->read($this->calendar(), $from, $to));

        $events = $this->reader($body)->read($this->calendar(), $from, $to, includeCancelled: true);
        $this->assertCount(1, $events);
        $this->assertSame('declined', $events[0]['status']);
    }

    public function testADeclineByAnotherAttendeeHidesNothing(): void
    {
        $body = $this->ownerFeed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Standup\r\nSTATUS:CONFIRMED\r\n".
            $this->attendee('owner@example.com', 'ACCEPTED').
            $this->attendee('colleague@example.com', 'DECLINED').
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(1, $events);
        $this->assertSame('confirmed', $events[0]['status']);
    }

    public function testACancelledEventStaysCancelledWhenTheOwnerDeclined(): void
    {
        $body = $this->ownerFeed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Both\r\nSTATUS:CANCELLED\r\n".
            $this->attendee('owner@example.com', 'DECLINED').
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
            includeCancelled: true,
        );

        $this->assertSame('cancelled', $events[0]['status']);
    }

    public function testADeclinedRecurringSeriesProducesNoOccurrence(): void
    {
        $body = $this->ownerFeed(
            "BEGIN:VEVENT\r\nUID:team@test\r\nSUMMARY:Point equipe\r\nSTATUS:CONFIRMED\r\n".
            $this->attendee('owner@example.com', 'DECLINED').
            "DTSTART:20260701T080000Z\r\nDTEND:20260701T083000Z\r\n".
            "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-07 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(0, $events);
    }

    public function testAnAcceptedOccurrenceOfADeclinedSeriesIsKept(): void
    {
        $body = $this->ownerFeed(
            "BEGIN:VEVENT\r\nUID:team@test\r\nSUMMARY:Point equipe\r\nSTATUS:CONFIRMED\r\n".
            $this->attendee('owner@example.com', 'DECLINED').
            "DTSTART:20260701T080000Z\r\nDTEND:20260701T083000Z\r\n".
            "RRULE:FREQ=DAILY\r\nEND:VEVENT\r\n".
            "BEGIN:VEVENT\r\nUID:team@test\r\nSUMMARY:Point equipe\r\nSTATUS:CONFIRMED\r\n".
            $this->attendee('owner@example.com', 'ACCEPTED').
            "RECURRENCE-ID:20260703T080000Z\r\n".
            "DTSTART:20260703T080000Z\r\nDTEND:20260703T083000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-07 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(1, $events);
        $this->assertEquals(new \DateTimeImmutable('2026-07-03T08:00:00Z'), new \DateTimeImmutable($events[0]['start']));
    }

    public function testTheOwnerIsReadFromAGoogleFeedUrl(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Declined\r\n".
            $this->attendee('Owner@Example.com', 'DECLINED').
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );
        $calendar = $this->calendar()->setUrl('https://1.1.1.1/calendar/ical/owner%40example.com/private-x/basic.ics');

        $events = $this->reader($body)->read(
            $calendar,
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(0, $events);
    }

    public function testADeclineIsIgnoredWhenTheFeedNamesNoOwner(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:a@test\r\nSUMMARY:Declined\r\n".
            $this->attendee('owner@example.com', 'DECLINED').
            "DTSTART:20260702T090000Z\r\nDTEND:20260702T093000Z\r\nEND:VEVENT\r\n"
        );

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-03 23:59:59', new \DateTimeZone('UTC')),
        );

        $this->assertCount(1, $events);
    }

    public function testFullyCancelledRecurringSeriesStaysBounded(): void
    {
        $body = $this->feed(
            "BEGIN:VEVENT\r\nUID:evil@test\r\nSUMMARY:Flood\r\nSTATUS:CANCELLED\r\n".
            "DTSTART:20260701T000000Z\r\nDTEND:20260701T000100Z\r\n".
            "RRULE:FREQ=MINUTELY\r\nEND:VEVENT\r\n"
        );

        $before = memory_get_usage();

        $events = $this->reader($body)->read(
            $this->calendar(),
            new \DateTimeImmutable('2026-07-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2027-07-01 00:00:00', new \DateTimeZone('UTC')),
        );

        $this->assertCount(0, $events);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_usage() - $before);
    }
}
