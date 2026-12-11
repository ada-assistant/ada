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

namespace App\MessageHandler;

use App\Message\RunDueScheduledTasks;
use App\Schedule\ScheduledTaskDispatcher;
use App\Schedule\StaleRunReaper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunDueScheduledTasksHandler
{
    public function __construct(
        private ScheduledTaskDispatcher $dispatcher,
        private StaleRunReaper $staleRunReaper,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RunDueScheduledTasks $message): void
    {
        $now = new \DateTimeImmutable();

        $this->staleRunReaper->reap($now);

        $report = $this->dispatcher->dispatchDue($now);

        if (!$report->isEmpty()) {
            $this->logger->info('Scheduled tasks dispatched.', ['dispatched' => \count($report->dispatched), 'failed' => \count($report->failures)]);
        }

        foreach ($report->failures as $failure) {
            $this->logger->error('Failed to dispatch scheduled task.', [
                'task_id' => $failure['task']->getId(),
                'exception' => $failure['error'],
            ]);
        }
    }
}
