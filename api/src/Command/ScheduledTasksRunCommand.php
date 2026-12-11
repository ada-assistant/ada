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

use App\Schedule\ScheduledTaskDispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:schedule:run',
    description: 'Run all due scheduled tasks immediately',
)]
final readonly class ScheduledTasksRunCommand
{
    public function __construct(
        private ScheduledTaskDispatcher $dispatcher,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $report = $this->dispatcher->dispatchDue(new \DateTimeImmutable());

        if ($report->isEmpty()) {
            $io->info('No due scheduled tasks found.');

            return Command::SUCCESS;
        }

        foreach ($report->dispatched as $task) {
            $io->writeln(\sprintf('  ✓ Dispatched: <info>%s</info> (id=%d)', $task->getTitle() ?? '', $task->getId()));
        }

        foreach ($report->failures as $failure) {
            $io->writeln(\sprintf('  ✗ Failed: <error>%s</error> — %s', $failure['task']->getTitle() ?? '', $failure['error']->getMessage()));
        }

        $dispatched = \count($report->dispatched);
        $errors = \count($report->failures);

        if ($errors > 0) {
            $io->warning(\sprintf('%d task(s) dispatched, %d error(s).', $dispatched, $errors));

            return Command::FAILURE;
        }

        $io->success(\sprintf('%d task(s) dispatched successfully.', $dispatched));

        return Command::SUCCESS;
    }
}
