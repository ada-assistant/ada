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

namespace App\Command;

use App\Enum\ScheduledTaskRunStatus;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'ada:schedule:status',
    description: 'Inspect scheduled tasks and their recent run history',
)]
final readonly class ScheduledTasksStatusCommand
{
    public function __construct(
        private ScheduledTaskRepository $taskRepository,
        private ScheduledTaskRunRepository $runRepository,
        private UserRepository $userRepository,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Show only tasks that are due for execution right now')] bool $due = false,
        #[Option(description: 'Filter by owner email address')] ?string $owner = null,
    ): int {
        $now = new \DateTimeImmutable();

        $dueOnly = $due;

        $ownerUser = null;
        if (null !== $owner) {
            $ownerUser = $this->userRepository->findOneByEmail($owner);
            if (null === $ownerUser) {
                $io->error(\sprintf('No user found with email "%s".', $owner));

                return Command::FAILURE;
            }
        }

        if ($dueOnly) {
            $tasks = $this->taskRepository->findDue($now);
            if (null !== $ownerUser) {
                $tasks = array_filter($tasks, static fn ($t) => $t->getOwner()?->getId() === $ownerUser->getId());
                $tasks = array_values($tasks);
            }
        } elseif (null !== $ownerUser) {
            $tasks = $this->taskRepository->findByOwner($ownerUser);
        } else {
            $tasks = $this->taskRepository->findAll();
        }

        if ([] === $tasks) {
            $io->info($dueOnly ? 'No tasks due right now.' : 'No scheduled tasks found.');

            return Command::SUCCESS;
        }

        $latestRuns = $this->runRepository->findLatestByTasks($tasks);

        $rows = [];
        $anomalies = [];

        foreach ($tasks as $task) {
            $id = $task->getId();
            $lastRun = $latestRuns[$id] ?? null;

            $runStatus = '—';
            $runAge = '—';

            if (null !== $lastRun) {
                $runStatus = $lastRun->getStatus()->label()->trans($this->translator);

                if (ScheduledTaskRunStatus::RUNNING === $lastRun->getStatus()) {
                    $ageSeconds = $now->getTimestamp() - $lastRun->getStartedAt()->getTimestamp();
                    $runAge = \sprintf('%d min ago', (int) ($ageSeconds / 60));

                    if ($ageSeconds > 600) {
                        $anomalies[] = \sprintf(
                            '[id=%d] "%s" has a RUNNING run started %s ago — worker may have crashed.',
                            $id,
                            $task->getTitle() ?? '',
                            $runAge,
                        );
                    }
                } else {
                    $runAge = $lastRun->getStartedAt()->format('d/m/Y H:i');
                }
            }

            if ($task->isActive() && null !== $task->getNextRunAt() && $task->getNextRunAt() < $now) {
                $anomalies[] = \sprintf(
                    '[id=%d] "%s" is active but nextRunAt (%s) is in the past — worker-scheduler may not be consuming scheduler_tasks.',
                    $id,
                    $task->getTitle() ?? '',
                    $task->getNextRunAt()->format('d/m/Y H:i'),
                );
            }

            if (!$task->isActive() && null === $task->getNextRunAt() && null === $lastRun) {
                $anomalies[] = \sprintf(
                    '[id=%d] "%s" is deactivated (one-off) but has no run record — RunScheduledTask may have been lost.',
                    $id,
                    $task->getTitle() ?? '',
                );
            }

            $rows[] = [
                $id,
                substr($task->getTitle() ?? '', 0, 30),
                $task->getOwner()?->getEmail() ?? '—',
                $task->isActive() ? '✓' : '✗',
                $task->isRecurring() ? $task->getCronExpression() : 'one-off',
                $task->getNextRunAt()?->format('d/m/Y H:i') ?? '—',
                $task->getLastRunAt()?->format('d/m/Y H:i') ?? '—',
                $runStatus,
                $runAge,
            ];
        }

        $io->table(
            ['ID', 'Title', 'Owner', 'Active', 'Schedule', 'Next run', 'Last run', 'Run status', 'Run at'],
            $rows,
        );

        if ([] !== $anomalies) {
            $io->warning('Anomalies detected:');
            foreach ($anomalies as $anomaly) {
                $io->writeln('  ⚠ '.$anomaly);
            }
        } else {
            $io->success(\sprintf('%d task(s) — no anomalies detected.', \count($tasks)));
        }

        return Command::SUCCESS;
    }
}
