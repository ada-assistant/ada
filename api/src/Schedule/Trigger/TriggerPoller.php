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

use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use App\Security\SecretCipher;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class TriggerPoller
{
    /**
     * @param iterable<TriggerInterface> $triggers
     */
    public function __construct(
        #[AutowireIterator('app.task_trigger')]
        private iterable $triggers,
        private ScheduledTaskRepository $tasks,
        private TriggerGuard $guard,
        private SecretCipher $cipher,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int the number of runs started
     */
    public function poll(\DateTimeImmutable $now): int
    {
        $triggers = [];
        foreach ($this->triggers as $trigger) {
            $triggers[$trigger->type()->value] = $trigger;
        }

        $occurrence = TriggerOccurrence::at($now);

        $started = 0;
        foreach ($this->tasks->findPollable() as $task) {
            $trigger = $triggers[$task->getTriggerType()->value] ?? null;
            if (null === $trigger) {
                continue;
            }

            try {
                $poll = $trigger->poll($task, $now);

                // before the dispatch, like the clock's advance(): what was seen is never replayed
                if ($poll->cursor !== $task->getTriggerCursor()) {
                    $this->tasks->persistTriggerCursor($task, $poll->cursor);
                }

                if (null === $poll->payload || !$this->guard->allow($task, $now)) {
                    continue;
                }

                $this->tasks->persistLastRun($task, $now);
                $this->messageBus->dispatch(new RunScheduledTask(
                    $task->getId() ?? throw new \LogicException('A polled task has an id.'),
                    $occurrence,
                    $task->getTriggerType(),
                    $this->cipher->encrypt($poll->payload),
                ));
                ++$started;
            } catch (TriggerSourceMissingException) {
                $this->guard->suspend($task, TriggerGuard::REASON_SOURCE_MISSING);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to poll the trigger of a task.', ['task_id' => $task->getId(), 'exception' => $e]);
            }
        }

        return $started;
    }
}
