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

namespace App\Tool\Calendar;

use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Entity\User;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Repository\CalendarRepository;
use App\Tool\Support\SetupAwareToolInterface;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Psr\Clock\ClockInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool('calendar_list_events', description: 'List calendar events over a date range, from the user\'s iCal calendars. Cancelled and declined events are excluded unless include_cancelled is true.', method: 'listEvents',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.calendar_check', 'lucide:calendar', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY)])]
final readonly class CalendarTool implements SetupAwareToolInterface
{
    private const int STALE_RANGE_DAYS = 30;

    public function __construct(
        private ConversationContext $conversationContext,
        private CalendarRepository $repository,
        private CalendarFeedReader $reader,
        private TurnStepCollector $steps,
        private ClockInterface $clock,
    ) {
    }

    public function setupKey(): string
    {
        return 'calendar';
    }

    public function isSetUp(): bool
    {
        $user = $this->conversationContext->get()?->getOwner();

        return $user instanceof User && $this->repository->countByOwner($user) > 0;
    }

    /**
     * @param string $date              YYYY-MM-DD, "today", "tomorrow" or "yesterday"; prefer the keyword for a relative day
     * @param string $date_end          same format as date; inclusive, defaults to date
     * @param string $calendar          Label; empty aggregates every calendar
     * @param bool   $include_cancelled Include cancelled/declined events; omit unless the user explicitly asks for those
     */
    public function listEvents(
        string $date = 'today',
        string $date_end = '',
        string $calendar = '',
        bool $include_cancelled = false,
    ): string {
        $start = $this->resolveDate($date);
        $end = '' !== $date_end ? $this->resolveDate($date_end) : $start;

        // the day boundaries are the app's own, the same zone the events are rendered in
        $timeZone = new \DateTimeZone(date_default_timezone_get());
        $startDt = new \DateTimeImmutable($start.' 00:00:00', $timeZone);
        $endDt = new \DateTimeImmutable($end.' 23:59:59', $timeZone);

        $events = [];
        foreach ($this->targets($calendar) as $cal) {
            if (null !== $cal->getId()) {
                $this->steps->attachSource('calendar', $cal->getId());
            }

            foreach ($this->reader->read($cal, $startDt, $endDt, $include_cancelled) as $event) {
                $event['calendar'] = $cal->getLabel();
                $events[] = $event;
            }
        }

        $this->sortByStart($events);

        $today = $this->today();
        $output = [
            'today' => $today,
            'date_start' => $start,
            'date_end' => $end,
            'events' => $events,
            'total' => \count($events),
        ];

        // a model without a clock sometimes guesses the date from its training data; let it see the mistake
        if ($endDt < new \DateTimeImmutable($today.' 00:00:00', $timeZone)->modify('-'.self::STALE_RANGE_DAYS.' days')) {
            $output['note'] = \sprintf('This range is in the past (today is %s). If you meant the current day, call again with date "today".', $today);
        }

        return ToolOutput::encode($output);
    }

    /**
     * @return list<Calendar>
     */
    private function targets(string $label): array
    {
        $calendars = $this->calendars();
        if ([] === $calendars) {
            throw new \RuntimeException('No calendar connected. Add an iCal calendar link in the calendar settings.');
        }

        if ('' === $label) {
            return $calendars;
        }

        foreach ($calendars as $calendar) {
            if (strtolower((string) $calendar->getLabel()) === strtolower($label)) {
                return [$calendar];
            }
        }

        throw new \InvalidArgumentException(\sprintf('No connected calendar named "%s". Available: %s.', $label, $this->labels($calendars)));
    }

    /**
     * @return list<Calendar>
     */
    private function calendars(): array
    {
        $user = $this->conversationContext->requireOwner();

        return $this->repository->findByOwner($user);
    }

    /**
     * @param list<Calendar> $calendars
     */
    private function labels(array $calendars): string
    {
        return implode(', ', array_map(static fn (Calendar $c): string => \sprintf('"%s"', $c->getLabel()), $calendars));
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function sortByStart(array &$events): void
    {
        usort($events, static fn (array $a, array $b): int => strcmp((string) ($a['start'] ?? ''), (string) ($b['start'] ?? '')));
    }

    private function resolveDate(string $date): string
    {
        $relative = match ($date) {
            'today' => '',
            'tomorrow' => '+1 day',
            'yesterday' => '-1 day',
            default => null,
        };

        if (null !== $relative) {
            return ('' === $relative ? $this->now() : $this->now()->modify($relative))->format('Y-m-d');
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \InvalidArgumentException(\sprintf('Invalid date format "%s". Expected YYYY-MM-DD, "today", "tomorrow" or "yesterday".', $date));
        }

        return $date;
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.$this->clock->now()->getTimestamp())->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function today(): string
    {
        return $this->now()->format('Y-m-d');
    }
}
