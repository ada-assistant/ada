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

namespace App\Schedule;

use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Advances and dispatches every scheduled task due at a given time. nextRunAt is advanced
 * before dispatch so a second tick cannot pick up a task still being processed; a failure
 * on one task is isolated and reported back rather than blocking the others.
 */
final readonly class ScheduledTaskDispatcher
{
    public function __construct(
        private ScheduledTaskRepository $repository,
        private ScheduleComputer $scheduleComputer,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function dispatchDue(\DateTimeImmutable $now): ScheduledTaskDispatchReport
    {
        $dispatched = [];
        $failures = [];

        foreach ($this->repository->findDue($now) as $task) {
            try {
                // capture the due occurrence before advance() overwrites nextRunAt
                $occurrence = $task->getNextRunAt() ?? throw new \LogicException('Due task has no nextRunAt.');
                $this->advance($task, $now);
                $this->messageBus->dispatch(new RunScheduledTask($task->getId() ?? throw new \LogicException('Task has no ID.'), $occurrence, TaskTrigger::SCHEDULE));
                $dispatched[] = $task;
            } catch (\Throwable $e) {
                $failures[] = ['task' => $task, 'error' => $e];
            }
        }

        return new ScheduledTaskDispatchReport($dispatched, $failures);
    }

    /**
     * Advances a task's timing state before dispatch so a slow worker or a second tick
     * within the same minute cannot execute the same task twice.
     */
    private function advance(ScheduledTask $task, \DateTimeImmutable $now): void
    {
        $task->setLastRunAt($now);

        if ($task->isRecurring()) {
            \assert(null !== $task->getCronExpression());
            $next = $this->scheduleComputer->nextCronRun($task->getCronExpression(), $task->getTimezone(), $now);
            // this occurrence still runs; there is no next one past the end date
            if (null !== $task->getEndsAt() && $next > $task->getEndsAt()) {
                $task->setActive(false)->setNextRunAt(null);
            } else {
                $task->setNextRunAt($next);
            }
        } else {
            $task->setActive(false)->setNextRunAt(null);
        }

        $this->entityManager->flush();
    }
}
