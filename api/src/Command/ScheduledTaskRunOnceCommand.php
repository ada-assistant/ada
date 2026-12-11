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

use App\Message\RunScheduledTask;
use App\MessageHandler\RunScheduledTaskHandler;
use App\Repository\ScheduledTaskRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

// bypasses ScheduledTaskDispatcher: nextRunAt and the active flag are left untouched.
#[AsCommand(
    name: 'ada:schedule:run-task',
    description: 'Execute a scheduled task immediately by ID (synchronous, for diagnostics)',
)]
final readonly class ScheduledTaskRunOnceCommand
{
    public function __construct(
        private ScheduledTaskRepository $taskRepository,
        private RunScheduledTaskHandler $handler,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The scheduled task ID to execute')] int $id,
    ): int {
        $task = $this->taskRepository->find($id);
        if (null === $task) {
            $io->error(\sprintf('No scheduled task found with ID %d.', $id));

            return Command::FAILURE;
        }

        $io->title(\sprintf('Running task [id=%d]: %s', $id, $task->getTitle() ?? ''));
        $io->text(\sprintf('Prompt: %s', $task->getPrompt() ?? ''));
        $io->newLine();
        $io->text('Executing synchronously…');

        ($this->handler)(new RunScheduledTask($id));

        $io->success(\sprintf(
            'Handler completed for task %d. Check the Scheduled tasks page or ada:schedule:status for the run result.',
            $id,
        ));

        return Command::SUCCESS;
    }
}
