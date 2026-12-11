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

namespace App\Calendar;

use App\Entity\Calendar;
use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Http\UrlRedactor;
use App\Integration\SourceSyncRecorder;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as ICalDateTime;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

final readonly class CalendarFeedReader
{
    // widest window we will ever expand; bounds how many instances a recurring event can produce
    private const int MAX_WINDOW_DAYS = 366;

    private const int MAX_EVENTS = 2000;

    private const int MAX_INSTANCES_PER_EVENT = 750;

    public function __construct(
        private GuardedFetcher $fetcher,
        private LoggerInterface $logger,
        private SourceSyncRecorder $syncRecorder,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function read(Calendar $calendar, \DateTimeImmutable $start, \DateTimeImmutable $end, bool $includeCancelled = false): array
    {
        $end = $this->clampWindow($start, $end);

        $vcalendar = $this->fetch($calendar);
        $owners = $this->ownerAddresses($calendar, $vcalendar);

        // date-only and floating values are read in the app's zone, so an all-day event spans local midnights
        $timeZone = new \DateTimeZone(date_default_timezone_get());
        $events = [];

        // expand recurrences one instance at a time; sabre's VCalendar::expand() buffers every instance and exhausts worker memory
        /** @var array<string, list<VEvent>> $recurring */
        $recurring = [];

        foreach ($vcalendar->select('VEVENT') as $vevent) {
            if (!$vevent instanceof VEvent) {
                continue;
            }

            if (isset($vevent->RRULE) || isset($vevent->RDATE) || isset($vevent->{'RECURRENCE-ID'})) {
                $uid = (string) ($vevent->UID ?? '');
                if ('' !== $uid) {
                    $recurring[$uid][] = $vevent;
                }

                continue;
            }

            if (!$this->overlaps($vevent, $start, $end)) {
                continue;
            }

            if (!$includeCancelled && $this->isHidden($vevent, $owners)) {
                continue;
            }

            $events[] = $this->normalizeEvent($vevent, $owners);
            if (\count($events) >= self::MAX_EVENTS) {
                $this->logTruncation($calendar);

                return $events;
            }
        }

        foreach ($recurring as $group) {
            $this->expandRecurring($calendar, $group, $start, $end, $timeZone, $includeCancelled, $owners, $events);
            if (\count($events) >= self::MAX_EVENTS) {
                $this->logTruncation($calendar);
                break;
            }
        }

        return $events;
    }

    /**
     * @param list<VEvent>               $group
     * @param list<string>               $owners
     * @param list<array<string, mixed>> $events
     */
    private function expandRecurring(Calendar $calendar, array $group, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeZone $timeZone, bool $includeCancelled, array $owners, array &$events): void
    {
        try {
            $iterator = new EventIterator($group, null, $timeZone);
            $iterator->fastForward($start);

            $perEvent = 0;
            while ($iterator->valid() && $iterator->getDtStart() < $end) {
                if ($iterator->getDtEnd() > $start) {
                    // count every occurrence traversed, kept or not — otherwise a series that is entirely
                    // cancelled never trips this bound and iterates unbounded over the whole window
                    if (\count($events) >= self::MAX_EVENTS || ++$perEvent > self::MAX_INSTANCES_PER_EVENT) {
                        return;
                    }

                    $vevent = $iterator->getEventObject();
                    if ($includeCancelled || !$this->isHidden($vevent, $owners)) {
                        $events[] = $this->normalizeEvent($vevent, $owners);

                        if (\count($events) >= self::MAX_EVENTS) {
                            return;
                        }
                    }
                }

                $iterator->next();
            }
        } catch (\Throwable $e) {
            // keep the instances already collected instead of failing the whole read
            $this->logger->warning('iCal recurring event skipped or truncated', [
                'calendar' => $calendar->getLabel(),
                'exception' => $e,
            ]);
        }
    }

    private function clampWindow(\DateTimeImmutable $start, \DateTimeImmutable $end): \DateTimeImmutable
    {
        $max = $start->add(new \DateInterval('P'.self::MAX_WINDOW_DAYS.'D'));

        return $end > $max ? $max : $end;
    }

    private function logTruncation(Calendar $calendar): void
    {
        $this->logger->warning('iCal feed truncated: too many events in the requested window', [
            'calendar' => $calendar->getLabel(),
            'limit' => self::MAX_EVENTS,
        ]);
    }

    public function validate(Calendar $calendar): void
    {
        $this->fetch($calendar);
    }

    private function fetch(Calendar $calendar): VCalendar
    {
        try {
            $vcalendar = $this->download($calendar);
        } catch (SourceFetchException $e) {
            $this->syncRecorder->failed($calendar, $e->getReason());

            throw $e;
        }

        $this->syncRecorder->succeeded($calendar, \count($vcalendar->select('VEVENT')));

        return $vcalendar;
    }

    private function download(Calendar $calendar): VCalendar
    {
        $url = $this->normalizeUrl((string) $calendar->getUrl());

        try {
            ['status' => $status, 'body' => $body] = $this->fetcher->get($url, ['Accept' => 'text/calendar, text/plain, */*']);
        } catch (\Throwable $e) {
            // the exception is not attached: its message quotes the feed URL, which is the secret
            $this->logger->warning('iCal feed request failed', [
                'calendar' => $calendar->getLabel(),
                'host' => UrlRedactor::host($url),
                'error_class' => $e::class,
                'error' => UrlRedactor::scrub($e->getMessage(), $url),
            ]);

            throw SourceFetchException::transport(\sprintf('Could not fetch the calendar feed: %s', UrlRedactor::scrub($e->getMessage(), $url)), $e);
        }

        if (200 !== $status) {
            $this->logger->warning('iCal feed answered an unexpected status', ['calendar' => $calendar->getLabel(), 'host' => UrlRedactor::host($url), 'status' => $status]);

            throw new SourceFetchException(\sprintf('Could not fetch the calendar feed (HTTP %d). Check the URL is a public iCal (.ics) link.', $status), \sprintf('HTTP %d', $status));
        }

        try {
            $vcalendar = Reader::read($body);
        } catch (\Throwable $e) {
            $this->logger->warning('iCal feed is not a valid document', ['calendar' => $calendar->getLabel(), 'host' => UrlRedactor::host($url), 'error_class' => $e::class]);

            throw new SourceFetchException('The URL did not return a valid iCalendar (.ics) document.', 'invalid_document', $e);
        }

        if (!$vcalendar instanceof VCalendar) {
            throw new SourceFetchException('The URL did not return a valid iCalendar (.ics) document.', 'invalid_document');
        }

        return $vcalendar;
    }

    private function overlaps(VEvent $vevent, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        $dtstart = $vevent->DTSTART ?? null;
        if (!$dtstart instanceof ICalDateTime) {
            return true;
        }

        $timeZone = new \DateTimeZone(date_default_timezone_get());
        $eventStart = \DateTimeImmutable::createFromInterface($dtstart->getDateTime($timeZone));

        $dtend = $vevent->DTEND ?? null;
        $eventEnd = $dtend instanceof ICalDateTime
            ? \DateTimeImmutable::createFromInterface($dtend->getDateTime($timeZone))
            : $eventStart;

        // DTEND is exclusive (an all-day event ends at the next midnight); only a zero-length event can touch the window start
        return $eventStart <= $end && ($eventEnd > $start || ($eventEnd == $eventStart && $eventEnd >= $start));
    }

    /**
     * @param list<string> $owners
     *
     * @return array<string, mixed>
     */
    private function normalizeEvent(VEvent $vevent, array $owners): array
    {
        return [
            'id' => isset($vevent->UID) ? (string) $vevent->UID : '',
            'summary' => isset($vevent->SUMMARY) ? (string) $vevent->SUMMARY : '',
            'start' => $this->formatDate($vevent->DTSTART ?? null),
            'end' => $this->formatDate($vevent->DTEND ?? null),
            'all_day' => $this->isAllDay($vevent->DTSTART ?? null),
            'location' => isset($vevent->LOCATION) ? (string) $vevent->LOCATION : null,
            'description' => isset($vevent->DESCRIPTION) ? (string) $vevent->DESCRIPTION : null,
            'organizer' => isset($vevent->ORGANIZER) ? $this->stripMailto((string) $vevent->ORGANIZER) : null,
            'status' => $this->status($vevent, $owners),
        ];
    }

    /**
     * @param list<string> $owners
     */
    private function status(VEvent $vevent, array $owners): ?string
    {
        $status = match (isset($vevent->STATUS) ? strtoupper(trim((string) $vevent->STATUS)) : '') {
            'CONFIRMED' => 'confirmed',
            'TENTATIVE' => 'tentative',
            'CANCELLED' => 'cancelled',
            default => null,
        };

        // an organizer's cancellation outweighs the owner's own answer
        if ('cancelled' !== $status && $this->isDeclinedBy($vevent, $owners)) {
            return 'declined';
        }

        return $status;
    }

    /**
     * @param list<string> $owners
     */
    private function isHidden(VEvent $vevent, array $owners): bool
    {
        return \in_array($this->status($vevent, $owners), ['cancelled', 'declined'], true);
    }

    /**
     * @param list<string> $owners
     */
    private function isDeclinedBy(VEvent $vevent, array $owners): bool
    {
        if ([] === $owners) {
            return false;
        }

        foreach ($vevent->select('ATTENDEE') as $attendee) {
            if (
                \in_array(strtolower($this->stripMailto((string) $attendee)), $owners, true)
                && 'DECLINED' === strtoupper((string) ($attendee['PARTSTAT'] ?? ''))
            ) {
                return true;
            }
        }

        return false;
    }

    // a declined invitation stays in the owner's feed as STATUS:CONFIRMED with PARTSTAT=DECLINED on their own
    // ATTENDEE line; Google names the owner in X-WR-CALNAME and in the secret URL (/calendar/ical/<address>/…)
    /**
     * @return list<string>
     */
    private function ownerAddresses(Calendar $calendar, VCalendar $vcalendar): array
    {
        $candidates = [];

        $name = isset($vcalendar->{'X-WR-CALNAME'}) ? trim((string) $vcalendar->{'X-WR-CALNAME'}) : '';
        if (false !== filter_var($name, \FILTER_VALIDATE_EMAIL)) {
            $candidates[] = $name;
        }

        if (1 === preg_match('#/calendar/ical/([^/]+)/#', $this->normalizeUrl((string) $calendar->getUrl()), $m)) {
            $segment = rawurldecode($m[1]);
            if (false !== filter_var($segment, \FILTER_VALIDATE_EMAIL)) {
                $candidates[] = $segment;
            }
        }

        return array_values(array_unique(array_map('strtolower', $candidates)));
    }

    private function formatDate(?Property $property): ?string
    {
        if (!$property instanceof ICalDateTime) {
            return null !== $property ? (string) $property : null;
        }

        $dateTime = $property->getDateTime();

        if (!$property->hasTime()) {
            return $dateTime->format('Y-m-d');
        }

        // the source feed encodes some events in UTC ("Z") and others with a local TZID —
        // normalize every timed instant to the app's own timezone so events never mix offsets
        return $dateTime->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DateTimeInterface::RFC3339);
    }

    private function isAllDay(?Property $property): bool
    {
        return $property instanceof ICalDateTime && !$property->hasTime();
    }

    private function stripMailto(string $value): string
    {
        return (string) preg_replace('/^mailto:/i', '', trim($value));
    }

    private function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if (str_starts_with(strtolower($url), 'webcal://')) {
            return 'https://'.substr($url, 9);
        }

        return $url;
    }
}
