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

namespace App\Tests\Command;

use App\Command\ScheduledTaskRunOnceCommand;
use App\Factory\ScheduledTaskFactory;
use App\Repository\ScheduledTaskRunRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduledTaskRunOnceCommandTest extends KernelTestCase
{
    public function testAnUnknownTaskFails(): void
    {
        [$exitCode, $text] = $this->invoke(9999);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('No scheduled task found with ID 9999.', $text);
    }

    public function testItRunsTheTaskSynchronouslyWithoutMovingItsSchedule(): void
    {
        $task = ScheduledTaskFactory::new()->daily()->create(['title' => 'Digest', 'prompt' => 'Summarise my day']);
        $nextRunAt = $task->getNextRunAt();

        [$exitCode, $text] = $this->invoke($task->getId());

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Running task [id='.$task->getId().']: Digest', $text);
        self::assertStringContainsString('Prompt: Summarise my day', $text);
        self::assertEquals($nextRunAt, $task->getNextRunAt());
        self::assertNotEmpty(self::getContainer()->get(ScheduledTaskRunRepository::class)->findBy(['task' => $task]));
    }

    /**
     * @return array{int, string}
     */
    private function invoke(int $id): array
    {
        $output = new BufferedOutput();
        $command = self::getContainer()->get(ScheduledTaskRunOnceCommand::class);

        $exitCode = $command(new SymfonyStyle(new ArrayInput([]), $output), $id);

        return [$exitCode, $output->fetch()];
    }
}
