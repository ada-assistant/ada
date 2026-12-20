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

namespace App\Api\Presenter;

use App\Api\Resource\ScheduledTaskUpcomingResource;
use App\Api\Resource\UpcomingEventTaskResource;
use App\Api\Resource\UpcomingOccurrenceResource;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduleLabelFormatter;
use Psr\Clock\ClockInterface;

final readonly class ScheduledTaskUpcomingPresenter
{
    public const int MAX_DAYS = 31;
    public const int MAX_PER_TASK = 48;
    public const int MAX_TOTAL = 300;

    public function __construct(
        private ScheduledTaskRepository $tasks,
        private ScheduleComputer $computer,
        private ScheduleLabelFormatter $labels,
        private ClockInterface $clock,
    ) {
    }

    public function upcoming(User $owner, int $days): ScheduledTaskUpcomingResource
    {
        $now = $this->clock->now();
        $until = $now->modify('+'.max(1, min($days, self::MAX_DAYS)).' days');

        $occurrences = [];
        $eventTasks = [];
        foreach ($this->tasks->findByOwner($owner) as $task) {
            if (!$task->isActive()) {
                continue;
            }

            if (TaskTrigger::SCHEDULE !== $task->getTriggerType()) {
                $eventTasks[] = new UpcomingEventTaskResource((int) $task->getId(), (string) $task->getTitle(), $task->getTriggerType()->value, $this->labels->format($task, $owner->getLocale()));

                continue;
            }

            foreach ($this->occurrencesOf($task, $now, $until) as $at) {
                $occurrences[] = ['at' => $at, 'task' => $task];
            }
        }

        usort($occurrences, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return new ScheduledTaskUpcomingResource(
            array_map(
                static fn (array $o): UpcomingOccurrenceResource => new UpcomingOccurrenceResource((int) $o['task']->getId(), (string) $o['task']->getTitle(), $o['task']->getTimezone(), $o['at']->format(\DATE_ATOM)),
                \array_slice($occurrences, 0, self::MAX_TOTAL),
            ),
            $eventTasks,
        );
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    private function occurrencesOf(ScheduledTask $task, \DateTimeImmutable $now, \DateTimeImmutable $until): array
    {
        $cron = $task->getCronExpression();
        if (null === $cron) {
            $runAt = $task->getRunAt();

            return null !== $runAt && $runAt > $now && $runAt <= $until ? [$runAt] : [];
        }

        try {
            $runs = $this->computer->runsBetween($cron, $task->getTimezone(), $now, $until, self::MAX_PER_TASK);
        } catch (\InvalidArgumentException) {
            return [];
        }

        // nothing after the last day: the task is over by then
        $end = $task->getEndsAt();

        return null === $end ? $runs : array_values(array_filter($runs, static fn (\DateTimeImmutable $run): bool => $run <= $end));
    }
}
