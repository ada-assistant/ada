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
    'schedule_edit',
    description: 'Update a scheduled task; only the fields you pass change. Get the id from schedule_list.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.schedule_edit', 'lucide:calendar-clock', PolicyDecision::ASK_USER, ToolDisclosure::SKILL, ToolMetadata::PERSONAL, sticky: true, temporary: false)],
)]
final readonly class ScheduleEditTool
{
    public function __construct(
        private ConversationContext $conversationContext,
        private ScheduledTaskRepository $taskRepository,
        private ScheduleComputer $scheduleComputer,
        private EntityManagerInterface $entityManager,
        private TriggerConfigurator $triggers,
    ) {
    }

    /**
     * @param string|null $prompt         self-contained: no chat history exists at run time
     * @param string|null $cron           5-field cron. Clears run_at.
     * @param string|null $run_at         ISO-8601. Clears cron.
     * @param string|null $timezone       IANA name
     * @param string|null $trigger        schedule, feed or calendar. Moving to schedule needs cron or run_at.
     * @param string|null $source         label of the feed or calendar to watch, "*" for all of them
     * @param int|null    $minutes_before calendar only: minutes before the event starts
     * @param string|null $keywords       comma-separated, "" to remove them
     * @param string|null $notify         always or when_relevant
     * @param bool|null   $remember       give each run the last result delivered and a notebook
     * @param string|null $ends_at        recurring cron only: last day it runs (YYYY-MM-DD), "" to remove it
     */
    public function __invoke(
        int $id,
        ?string $title = null,
        ?string $prompt = null,
        ?string $cron = null,
        ?string $run_at = null,
        ?string $timezone = null,
        ?bool $active = null,
        ?string $trigger = null,
        ?string $source = null,
        ?int $minutes_before = null,
        ?string $keywords = null,
        ?string $ends_at = null,
        ?string $notify = null,
        ?bool $remember = null,
    ): string {
        $owner = $this->conversationContext->requireOwner();
        $task = null;

        try {
            $task = $this->taskRepository->findOneByIdAndOwner($id, $owner);
            if (null === $task) {
                throw new \InvalidArgumentException(\sprintf('Scheduled task #%d not found.', $id));
            }

            if (null !== $cron && null !== $run_at) {
                throw new \InvalidArgumentException('Provide "cron" OR "run_at", not both.'); // edit: both null is OK (keeps existing)
            }

            if (null !== $title) {
                $task->setTitle($title);
            }
            if (null !== $prompt) {
                $task->setPrompt($prompt);
            }
            if (null !== $active) {
                $task->setActive($active);
            }
            if (null !== $notify) {
                $task->setNotifyMode(TaskNotifyMode::tryFrom($notify) ?? throw new \InvalidArgumentException('"notify" is always or when_relevant.'));
            }
            if (null !== $remember) {
                $task->setRemember($remember);
            }

            $this->applyTrigger($task, $trigger, null !== $cron || null !== $run_at, $source, $minutes_before, $keywords);

            // back from a pause, a polled trigger starts from what is there now
            if (true === $active && $task->getTriggerType()->isPolled()) {
                $task->setTriggerCursor(null);
            }

            $effectiveTz = $timezone ?? $task->getTimezone();
            if (null !== $timezone) {
                $this->scheduleComputer->assertTimezone($timezone);
                $task->setTimezone($timezone);
            }

            $now = new \DateTimeImmutable();

            if (null !== $cron) {
                $this->scheduleComputer->assertNotTooFrequent($cron, $effectiveTz, $now);
                $nextRunAt = $this->scheduleComputer->nextCronRun($cron, $effectiveTz, $now);
                $task->setCronExpression($cron)->setRunAt(null)->setNextRunAt($nextRunAt);
            } elseif (null !== $run_at) {
                $runAt = $this->scheduleComputer->parseOneOffRunAt($run_at, $effectiveTz, $now);
                $task->setRunAt($runAt)->setCronExpression(null)->setNextRunAt($runAt);
            } elseif (null !== $timezone && null !== $task->getCronExpression()) {
                $nextRunAt = $this->scheduleComputer->nextCronRun($task->getCronExpression(), $effectiveTz, $now);
                $task->setNextRunAt($nextRunAt);
            }

            if (null !== $ends_at) {
                if (null === $task->getCronExpression()) {
                    throw new \InvalidArgumentException('"ends_at" only applies to a recurring "cron" task.');
                }
                $task->setEndsAt('' === $ends_at ? null : $this->scheduleComputer->endOfDay($ends_at, $effectiveTz, $now));
            }
            if (null !== $task->getRunAt()) {
                $task->setEndsAt(null);
            }

            if (true === $active && null === $task->getNextRunAt() && null !== $task->getCronExpression()) {
                $nextRunAt = $this->scheduleComputer->nextCronRun($task->getCronExpression(), $task->getTimezone(), $now);
                $task->setNextRunAt($nextRunAt);
            }

            if (null !== $title) {
                // keep the linked conversation title in sync for the sidebar
                $task->getConversation()?->setTitle($title);
            }

            $this->entityManager->flush();

            return ToolOutput::encode([
                'updated' => true,
                'id' => $task->getId(),
                'title' => $task->getTitle(),
                'active' => $task->isActive(),
                'next_run_at' => $task->getNextRunAt()?->format(\DateTimeInterface::ATOM),
                'recurring' => $task->isRecurring(),
                'trigger' => $task->getTriggerType()->value,
            ]);
        } catch (\InvalidArgumentException $e) {
            // the task is managed: what was set before the refusal would be written by the turn's next flush
            if (null !== $task) {
                $this->entityManager->refresh($task);
            }

            return ToolOutput::encode(['updated' => false, 'error' => $e->getMessage()]);
        }
    }

    private function applyTrigger(ScheduledTask $task, ?string $trigger, bool $clockGiven, ?string $source, ?int $minutesBefore, ?string $keywords): void
    {
        // a cron or a run_at alone puts the task back on the clock
        $type = null === $trigger ? ($clockGiven ? TaskTrigger::SCHEDULE : $task->getTriggerType()) : TaskTrigger::tryFrom($trigger);
        $touched = $type !== $task->getTriggerType() || null !== $source || null !== $minutesBefore || null !== $keywords;
        if (!$touched) {
            return;
        }

        if (null === $type || TaskTrigger::WEBHOOK === $type) {
            throw new \InvalidArgumentException('"trigger" is schedule, feed or calendar. A webhook trigger is set by the user, from the Scheduled tasks page.');
        }

        if (TaskTrigger::SCHEDULE === $type) {
            if (!$clockGiven) {
                throw new \InvalidArgumentException('A schedule trigger needs "cron" or "run_at".');
            }

            $this->triggers->apply($task, $type);

            return;
        }

        if ($clockGiven) {
            throw new \InvalidArgumentException(\sprintf('A %s trigger takes no "cron" or "run_at".', $type->value));
        }

        $owner = $task->getOwner() ?? throw new \LogicException('A task has an owner.');
        $config = $type === $task->getTriggerType() ? $task->getTriggerConfig() : [];
        if (null !== $source) {
            $config[TaskTrigger::FEED === $type ? 'feed_id' : 'calendar_id'] = $this->triggers->sourceId($owner, $type, $source);
        }
        if (null !== $minutesBefore) {
            $config['minutes_before'] = $minutesBefore;
        }
        if (null !== $keywords) {
            $config['keywords'] = $keywords;
        }

        $active = $task->isActive();
        $this->triggers->apply($task, $type, $config);
        $task->setActive($active);
    }
}
