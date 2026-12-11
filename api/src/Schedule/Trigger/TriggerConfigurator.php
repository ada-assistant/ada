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

use App\Entity\Calendar;
use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;

/**
 * The one place a task's trigger is set, for the form and the agent's tools alike: it checks that
 * the source is the owner's, normalises the configuration and resets what the previous trigger left.
 */
class TriggerConfigurator
{
    public function __construct(
        private readonly FeedRepository $feeds,
        private readonly CalendarRepository $calendars,
    ) {
    }

    /**
     * The caller sets the clock fields (cron / runAt / nextRunAt) of a SCHEDULE task itself.
     *
     * @param array{feed_id?: ?int, calendar_id?: ?int, minutes_before?: ?int, keywords?: mixed} $config
     *
     * @throws InvalidTriggerConfigException
     */
    public function apply(ScheduledTask $task, TaskTrigger $trigger, array $config = []): void
    {
        $normalized = match ($trigger) {
            TaskTrigger::FEED => $this->feedConfig($task, $config),
            TaskTrigger::CALENDAR => $this->calendarConfig($task, $config),
            default => [],
        };

        // another trigger or another source: what the previous one had seen means nothing any more
        if ($trigger !== $task->getTriggerType() || $normalized !== $task->getTriggerConfig()) {
            $task->setTriggerCursor(null);
        }

        $task->setTriggerType($trigger)->setTriggerConfig($normalized);

        if (TaskTrigger::WEBHOOK !== $trigger) {
            $task->setWebhookTokenHash(null);
        }

        if (TaskTrigger::SCHEDULE !== $trigger) {
            $task->setCronExpression(null)->setRunAt(null)->setNextRunAt(null)->setActive(true);
        }
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function feedConfig(ScheduledTask $task, array $config): array
    {
        $feedId = $config['feed_id'] ?? null;
        if (null !== $feedId && !$this->owns($task, $this->feeds->find($feedId))) {
            throw new InvalidTriggerConfigException('Unknown feed.', 'feed_id', 'validator.trigger.unknown_feed');
        }

        return array_filter(['feed_id' => $feedId, 'keywords' => $this->keywords($config)], static fn (mixed $value): bool => null !== $value && [] !== $value);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function calendarConfig(ScheduledTask $task, array $config): array
    {
        $calendarId = $config['calendar_id'] ?? null;
        if (null !== $calendarId && !$this->owns($task, $this->calendars->find($calendarId))) {
            throw new InvalidTriggerConfigException('Unknown calendar.', 'calendar_id', 'validator.trigger.unknown_calendar');
        }

        $minutes = $config['minutes_before'] ?? CalendarTrigger::DEFAULT_MINUTES_BEFORE;
        if (!\is_int($minutes) || $minutes < 0 || $minutes > CalendarTrigger::MAX_MINUTES_BEFORE) {
            throw new InvalidTriggerConfigException(\sprintf('minutes_before must be between 0 and %d.', CalendarTrigger::MAX_MINUTES_BEFORE), 'minutes_before', 'validator.trigger.minutes_before');
        }

        return array_filter(['calendar_id' => $calendarId, 'minutes_before' => $minutes, 'keywords' => $this->keywords($config)], static fn (mixed $value): bool => null !== $value && [] !== $value);
    }

    /**
     * The id of the feed or calendar the model named by its label; null for "all of them".
     *
     * @throws InvalidTriggerConfigException
     */
    public function sourceId(User $owner, TaskTrigger $trigger, ?string $label): ?int
    {
        $label = trim($label ?? '');
        if ('' === $label || '*' === $label || !$trigger->isPolled()) {
            return null;
        }

        $sources = TaskTrigger::FEED === $trigger ? $this->feeds->findByOwner($owner) : $this->calendars->findByOwner($owner);
        foreach ($sources as $source) {
            if (0 === strcasecmp((string) $source->getLabel(), $label)) {
                return $source->getId();
            }
        }

        throw new InvalidTriggerConfigException(\sprintf('No %s named "%s". Available: %s.', $trigger->value, $label, implode(', ', array_map(static fn (Feed|Calendar $source): string => (string) $source->getLabel(), $sources)) ?: 'none'), 'source', 'validator.trigger.unknown_'.$trigger->value);
    }

    /**
     * The trigger's settings as a tool lists them, sources by their label.
     *
     * @return array<string, mixed>
     */
    public function describe(ScheduledTask $task): array
    {
        $config = $task->getTriggerConfig();
        $source = match ($task->getTriggerType()) {
            TaskTrigger::FEED => isset($config['feed_id']) ? $this->feeds->find($config['feed_id'])?->getLabel() : '*',
            TaskTrigger::CALENDAR => isset($config['calendar_id']) ? $this->calendars->find($config['calendar_id'])?->getLabel() : '*',
            default => null,
        };

        return array_filter([
            'source' => $source,
            'minutes_before' => $config['minutes_before'] ?? null,
            'keywords' => $config['keywords'] ?? null,
        ], static fn (mixed $value): bool => null !== $value);
    }

    private function owns(ScheduledTask $task, Feed|Calendar|null $source): bool
    {
        return null !== $source && null !== $task->getOwner() && $source->getOwner() === $task->getOwner();
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private function keywords(array $config): array
    {
        $keywords = TriggerKeywords::of($config['keywords'] ?? null);
        if (\count($keywords) > TriggerKeywords::MAX_COUNT) {
            throw new InvalidTriggerConfigException(\sprintf('At most %d keywords.', TriggerKeywords::MAX_COUNT), 'keywords', 'validator.trigger.keywords');
        }

        foreach ($keywords as $keyword) {
            if (mb_strlen($keyword) > TriggerKeywords::MAX_LENGTH) {
                throw new InvalidTriggerConfigException(\sprintf('A keyword is at most %d characters.', TriggerKeywords::MAX_LENGTH), 'keywords', 'validator.trigger.keywords');
            }
        }

        return $keywords;
    }
}
