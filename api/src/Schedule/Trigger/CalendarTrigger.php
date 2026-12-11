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

namespace App\Schedule\Trigger;

use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use App\Http\SourceFetchException;
use App\Repository\CalendarRepository;
use Psr\Log\LoggerInterface;

/**
 * Fires some minutes before the events of a calendar of the owner (one, or all). The cursor is, per
 * calendar, the end of the window already announced: the next pass starts there, so a late or missed
 * pass announces what it skipped, and nothing is announced twice.
 */
final readonly class CalendarTrigger implements TriggerInterface
{
    public const int DEFAULT_MINUTES_BEFORE = 15;
    public const int MAX_MINUTES_BEFORE = 1440;

    // how far one pass looks past the lead time; the poll interval, so two passes meet
    private const int WINDOW_SECONDS = 300;
    private const int MAX_EVENTS = 20;
    private const int MAX_DESCRIPTION_CHARS = 300;

    public function __construct(
        private CalendarRepository $calendars,
        private CalendarFeedReader $reader,
        private LoggerInterface $logger,
    ) {
    }

    public function type(): TaskTrigger
    {
        return TaskTrigger::CALENDAR;
    }

    public function poll(ScheduledTask $task, \DateTimeImmutable $now): TriggerPoll
    {
        $config = $task->getTriggerConfig();
        $keywords = TriggerKeywords::of($config['keywords'] ?? null);
        $minutes = \is_int($config['minutes_before'] ?? null) ? $config['minutes_before'] : self::DEFAULT_MINUTES_BEFORE;
        $previous = $task->getTriggerCursor()['until'] ?? [];
        $previous = \is_array($previous) ? $previous : [];

        $lead = $now->modify(\sprintf('+%d minutes', $minutes));
        $upper = $lead->modify(\sprintf('+%d seconds', self::WINDOW_SECONDS));

        $until = [];
        $events = [];
        foreach ($this->calendarsOf($task) as $calendar) {
            $key = 'c'.$calendar->getId();
            $announced = \is_string($previous[$key] ?? null) ? (\DateTimeImmutable::createFromFormat(\DATE_ATOM, $previous[$key]) ?: null) : null;
            // never before now: an event that already started is not announced
            $lower = max($announced ?? $lead, $now);

            if ($lower >= $upper) {
                $until[$key] = $previous[$key];

                continue;
            }

            try {
                $read = $this->reader->read($calendar, $lower, $upper);
            } catch (SourceFetchException $e) {
                $this->logger->warning('A calendar trigger could not read its calendar.', ['task_id' => $task->getId(), 'calendar_id' => $calendar->getId(), 'reason' => $e->getReason()]);
                if (isset($previous[$key])) {
                    $until[$key] = $previous[$key];
                }

                continue;
            }

            $until[$key] = $upper->format(\DATE_ATOM);

            foreach ($read as $event) {
                $start = $this->startOf($event);
                if (null === $start || $start < $lower || $start >= $upper) {
                    continue;
                }

                $text = implode(' ', array_filter([$event['summary'] ?? '', $event['location'] ?? '', $event['description'] ?? ''], is_string(...)));
                if (TriggerKeywords::match($keywords, $text)) {
                    $events[$start->format('U').'|'.($event['id'] ?? '').'|'.$key] = $this->line($calendar, $event, $start, $now);
                }
            }
        }

        $cursor = ['until' => $until];
        if ([] === $events) {
            return new TriggerPoll($cursor);
        }

        ksort($events);

        return new TriggerPoll($cursor, "Upcoming events:\n\n".implode("\n\n", \array_slice($events, 0, self::MAX_EVENTS)));
    }

    /**
     * @return list<Calendar>
     */
    private function calendarsOf(ScheduledTask $task): array
    {
        $owner = $task->getOwner();
        $calendars = null === $owner ? [] : $this->calendars->findByOwner($owner);

        $calendarId = $task->getTriggerConfig()['calendar_id'] ?? null;
        if (null === $calendarId) {
            return $calendars;
        }

        $calendars = array_values(array_filter($calendars, static fn (Calendar $calendar): bool => $calendar->getId() === $calendarId));
        if ([] === $calendars) {
            throw new TriggerSourceMissingException('The calendar this task watches no longer exists.');
        }

        return $calendars;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function startOf(array $event): ?\DateTimeImmutable
    {
        // an all-day event has no moment to be minutes away from
        if (true === ($event['all_day'] ?? false) || !\is_string($event['start'] ?? null)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat(\DATE_RFC3339, $event['start']) ?: null;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function line(Calendar $calendar, array $event, \DateTimeImmutable $start, \DateTimeImmutable $now): string
    {
        $line = \sprintf(
            '- [%s] %s — starts %s (in %d min)',
            $calendar->getLabel(),
            '' !== ($event['summary'] ?? '') ? $event['summary'] : '(untitled)',
            $event['start'],
            (int) round(($start->getTimestamp() - $now->getTimestamp()) / 60),
        );

        if (\is_string($event['end'] ?? null)) {
            $line .= ', ends '.$event['end'];
        }

        if (\is_string($event['location'] ?? null) && '' !== $event['location']) {
            $line .= "\n  Location: ".$event['location'];
        }

        if (\is_string($event['description'] ?? null) && '' !== $event['description']) {
            $description = preg_replace('/\s+/u', ' ', $event['description']) ?? '';
            $line .= "\n  ".(mb_strlen($description) > self::MAX_DESCRIPTION_CHARS ? mb_substr($description, 0, self::MAX_DESCRIPTION_CHARS).'…' : $description);
        }

        return $line;
    }
}
