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

namespace App\Tool\Schedule;

use App\Ai\ConversationContext;
use App\Entity\ScheduledTask;
use App\Enum\PolicyDecision;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Enum\ToolDisclosure;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool(
    'schedule_create',
    description: 'Create a task run on a cron, once (run_at) or on a feed/calendar trigger. Read the schedule skill first.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.schedule_create', 'lucide:calendar-clock', PolicyDecision::ASK_USER, ToolDisclosure::SKILL, ToolMetadata::PERSONAL, sticky: true, temporary: false)],
)]
final readonly class ScheduleCreateTool
{
    public function __construct(
        private ConversationContext $conversationContext,
        private ScheduleComputer $scheduleComputer,
        private EntityManagerInterface $entityManager,
        private ScheduledTaskRepository $taskRepository,
        private TriggerConfigurator $triggers,
    ) {
    }

    /**
     * @param string      $prompt         self-contained: no chat history exists at run time
     * @param string|null $cron           5-field cron. Mutually exclusive with run_at.
     * @param string|null $run_at         ISO-8601. Mutually exclusive with cron.
     * @param string|null $timezone       IANA name. Defaults to the user's timezone.
     * @param string      $trigger        schedule (cron or run_at), feed (new articles) or calendar (before an event)
     * @param string|null $source         label of the feed or calendar to watch. Omit for all of them.
     * @param int|null    $minutes_before calendar only: minutes before the event starts (default 15)
     * @param string|null $keywords       feed or calendar: comma-separated, run only when one matches
     * @param string      $notify         always (every run is notified) or when_relevant (only a run that found something to say; the condition goes in the prompt)
     * @param bool        $remember       give each run the last result delivered and a notebook (task_note_save); use it to compare with the previous run
     * @param string|null $ends_at        recurring cron only: last day it runs (YYYY-MM-DD, in the task's timezone)
     */
    public function __invoke(
        string $title,
        string $prompt,
        ?string $cron = null,
        ?string $run_at = null,
        ?string $timezone = null,
        string $trigger = 'schedule',
        ?string $source = null,
        ?int $minutes_before = null,
        ?string $keywords = null,
        ?string $ends_at = null,
        string $notify = 'always',
        bool $remember = false,
    ): string {
        $owner = $this->conversationContext->requireOwner();

        if (TaskTrigger::SCHEDULE->value !== $trigger) {
            return $this->createTriggered($title, $prompt, $trigger, $cron ?? $run_at, $source, $minutes_before, $keywords, $notify, $remember);
        }

        try {
            $mode = $this->notifyMode($notify);
            $this->scheduleComputer->assertExactlyOneTrigger($cron, $run_at);

            $timezone ??= $owner->getTimezone() ?? date_default_timezone_get();
            $this->scheduleComputer->assertTimezone($timezone);

            $now = new \DateTimeImmutable();

            // compute schedule values before the idempotence guard, so a retried tool call doesn't duplicate the task
            $endsAt = null;
            if (null !== $ends_at && null === $cron) {
                throw new \InvalidArgumentException('"ends_at" only applies to a recurring "cron" task.');
            }

            if (null !== $cron) {
                $this->scheduleComputer->assertNotTooFrequent($cron, $timezone, $now);
                $nextRunAt = $this->scheduleComputer->nextCronRun($cron, $timezone, $now);
                $runAt = null;
                $endsAt = null === $ends_at ? null : $this->scheduleComputer->endOfDay($ends_at, $timezone, $now);
            } else {
                $runAt = $this->scheduleComputer->parseOneOffRunAt($run_at, $timezone, $now);
                $nextRunAt = $runAt;
            }
        } catch (\InvalidArgumentException $e) {
            return ToolOutput::encode(['created' => false, 'error' => $e->getMessage()]);
        }

        $existing = $this->taskRepository->findActiveDuplicate($owner, $nextRunAt, $title, $prompt);
        if (null !== $existing) {
            return ToolOutput::encode([
                'created' => false,
                'duplicate' => true,
                'id' => $existing->getId(),
                'title' => $existing->getTitle(),
                'next_run_at' => $existing->getNextRunAt()?->format(\DateTimeInterface::ATOM),
                'recurring' => $existing->isRecurring(),
            ]);
        }

        $task = (new ScheduledTask())
            ->setOwner($owner)
            ->setTitle($title)
            ->setPrompt($prompt)
            // stored explicitly, like the UI does: reordering the configuration later must never
            // silently change how an existing task runs
            ->setModel($owner->getDefaultTier())
            ->setTimezone($timezone)
            ->setNotifyMode($mode)
            ->setRemember($remember);

        if (null !== $cron) {
            $task->setCronExpression($cron)->setNextRunAt($nextRunAt)->setEndsAt($endsAt);
        } else {
            $task->setRunAt($runAt)->setNextRunAt($nextRunAt);
        }

        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return ToolOutput::encode([
            'created' => true,
            'id' => $task->getId(),
            'title' => $task->getTitle(),
            'next_run_at' => $task->getNextRunAt()?->format(\DateTimeInterface::ATOM),
            'recurring' => $task->isRecurring(),
        ]);
    }

    private function notifyMode(string $notify): TaskNotifyMode
    {
        return TaskNotifyMode::tryFrom($notify) ?? throw new \InvalidArgumentException('"notify" is always or when_relevant.');
    }

    private function createTriggered(string $title, string $prompt, string $trigger, ?string $clock, ?string $source, ?int $minutesBefore, ?string $keywords, string $notify, bool $remember): string
    {
        $owner = $this->conversationContext->requireOwner();

        try {
            $type = TaskTrigger::tryFrom($trigger);
            if (null === $type || !$type->isPolled()) {
                // a webhook URL is a secret shown once to the user, never to the model
                throw new \InvalidArgumentException('"trigger" is schedule, feed or calendar. A webhook task is created by the user, from the Scheduled tasks page.');
            }

            if (null !== $clock) {
                throw new \InvalidArgumentException(\sprintf('A %s trigger takes no "cron" or "run_at".', $type->value));
            }

            foreach ($this->taskRepository->findByOwner($owner) as $existing) {
                if ($existing->isActive() && $existing->getTriggerType() === $type && $existing->getTitle() === $title && $existing->getPrompt() === $prompt) {
                    return ToolOutput::encode(['created' => false, 'duplicate' => true, 'id' => $existing->getId(), 'title' => $existing->getTitle(), 'trigger' => $type->value]);
                }
            }

            $task = (new ScheduledTask())
                ->setOwner($owner)
                ->setTitle($title)
                ->setPrompt($prompt)
                ->setModel($owner->getDefaultTier())
                ->setTimezone($owner->getTimezone() ?? date_default_timezone_get())
                ->setNotifyMode($this->notifyMode($notify))
                ->setRemember($remember);

            $sourceId = $this->triggers->sourceId($owner, $type, $source);
            $this->triggers->apply($task, $type, [
                'feed_id' => TaskTrigger::FEED === $type ? $sourceId : null,
                'calendar_id' => TaskTrigger::CALENDAR === $type ? $sourceId : null,
                'minutes_before' => $minutesBefore,
                'keywords' => $keywords,
            ]);
        } catch (\InvalidArgumentException $e) {
            return ToolOutput::encode(['created' => false, 'error' => $e->getMessage()]);
        }

        $this->entityManager->persist($task);
        $this->entityManager->flush();

        return ToolOutput::encode(['created' => true, 'id' => $task->getId(), 'title' => $task->getTitle(), 'trigger' => $type->value]);
    }
}
