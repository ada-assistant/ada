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

use App\Api\Resource\ScheduledTaskDetailResource;
use App\Api\Resource\ScheduledTaskNoteResource;
use App\Api\Resource\ScheduledTaskRunDetailResource;
use App\Api\Resource\ScheduledTaskStatsResource;
use App\Api\Resource\SourceReadResource;
use App\Entity\Calendar;
use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Entity\ScheduledTaskRun;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Integration\SourceUsageIndex;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduleLabelFormatter;
use Psr\Clock\ClockInterface;

final readonly class ScheduledTaskDetailPresenter
{
    private const int UPCOMING_RUNS = 3;

    public function __construct(
        private ScheduledTaskPresenter $tasks,
        private MessagePresenter $messages,
        private IntegrationPresenter $integrations,
        private ScheduledTaskRunRepository $runs,
        private ScheduleComputer $computer,
        private ScheduleLabelFormatter $labels,
        private SourceUsageIndex $usage,
        private CalendarRepository $calendars,
        private FeedRepository $feeds,
        private ClockInterface $clock,
    ) {
    }

    public function detail(ScheduledTask $task, User $viewer): ScheduledTaskDetailResource
    {
        ['run_count' => $runCount, 'success_count' => $successCount] = $this->runs->statsFor($task);
        ['count' => $silentCount, 'since' => $silentSince] = $this->runs->silentStreak($task);

        return new ScheduledTaskDetailResource(
            $this->tasks->present($task, $this->runs->findRunning($task)),
            null === ($latest = $this->runs->findLatestFinished($task)) ? null : $this->run($latest),
            new ScheduledTaskStatsResource($runCount, $successCount, $silentCount, $silentSince?->format(\DATE_ATOM)),
            array_map(static fn (\DateTimeImmutable $at): string => $at->format(\DATE_ATOM), $this->upcoming($task)),
            $this->labels->format($task, $viewer->getLocale()),
            $this->sourcesRead($task),
            $this->triggerSource($task),
            null === $task->getNote() || '' === $task->getNote() ? null : new ScheduledTaskNoteResource($task->getNote(), $task->getNoteUpdatedAt()?->format(\DATE_ATOM)),
        );
    }

    public function run(ScheduledTaskRun $run): ScheduledTaskRunDetailResource
    {
        $task = $run->getTask() ?? throw new \LogicException('A run has a task.');
        ['previous' => $previous, 'next' => $next] = $this->runs->neighbours($run);

        return new ScheduledTaskRunDetailResource(
            $this->tasks->run($run),
            $task->getId() ?? 0,
            (string) $task->getTitle(),
            null === $run->getMessage() ? null : $this->messages->present($run->getMessage()),
            $run->getOutput(),
            $this->messages->steps($run->getSteps() ?? []),
            $run->getTriggerPayload(),
            $previous,
            $next,
        );
    }

    private function triggerSource(ScheduledTask $task): ?SourceReadResource
    {
        $config = $task->getTriggerConfig();
        [$type, $entity] = match ($task->getTriggerType()) {
            TaskTrigger::FEED => ['feed', isset($config['feed_id']) ? $this->feeds->find($config['feed_id']) : null],
            TaskTrigger::CALENDAR => ['calendar', isset($config['calendar_id']) ? $this->calendars->find($config['calendar_id']) : null],
            default => ['', null],
        };

        if (null === $entity || $entity->getOwner() !== $task->getOwner()) {
            return null;
        }

        return new SourceReadResource($type, (int) $entity->getId(), (string) $entity->getLabel(), $this->integrations->sync($entity)->status);
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    public function upcoming(ScheduledTask $task): array
    {
        if (!$task->isActive()) {
            return [];
        }

        $now = $this->clock->now();
        $cron = $task->getCronExpression();
        if (null === $cron) {
            $runAt = $task->getRunAt();

            return null !== $runAt && $runAt > $now ? [$runAt] : [];
        }

        try {
            return $this->computer->nextCronRuns($cron, $task->getTimezone(), $now, self::UPCOMING_RUNS);
        } catch (\InvalidArgumentException|\RuntimeException) {
            return [];
        }
    }

    /**
     * @return list<SourceReadResource>
     */
    private function sourcesRead(ScheduledTask $task): array
    {
        $owner = $task->getOwner();
        $read = [];
        foreach ($this->usage->sourcesReadBy($task) as $source) {
            $entity = 'calendar' === $source['type'] ? $this->calendars->find($source['id']) : ('feed' === $source['type'] ? $this->feeds->find($source['id']) : null);
            // a deleted source, or an id that is not the owner's, is not listed
            if (!$entity instanceof Calendar && !$entity instanceof Feed || $entity->getOwner() !== $owner) {
                continue;
            }

            $read[] = new SourceReadResource($source['type'], $source['id'], (string) $entity->getLabel(), $this->integrations->sync($entity)->status);
        }

        return $read;
    }
}
