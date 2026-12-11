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

use App\Command\ScheduledTasksStatusCommand;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduledTasksStatusCommandTest extends KernelTestCase
{
    private ScheduledTasksStatusCommand $command;

    protected function setUp(): void
    {
        $this->command = self::getContainer()->get(ScheduledTasksStatusCommand::class);
    }

    /**
     * @return array{int, string} the exit code and the captured output
     */
    private function runStatusCommand(bool $due = false, ?string $owner = null): array
    {
        $buffered = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $buffered);

        $exitCode = ($this->command)($io, $due, $owner);

        return [$exitCode, $buffered->fetch()];
    }

    public function testNoTasksReturnsSuccess(): void
    {
        [$exitCode, $text] = $this->runStatusCommand();

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No scheduled tasks found', $text);
    }

    public function testListsTasksWithRunStatus(): void
    {
        $task = ScheduledTaskFactory::createOne(['title' => 'My daily task']);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);

        [, $text] = $this->runStatusCommand();

        self::assertStringContainsString('My daily task', $text);
        self::assertStringContainsString('Success', $text);
    }

    public function testFilterByOwnerEmail(): void
    {
        $owner = UserFactory::createOne(['email' => 'filter@example.com']);
        $other = UserFactory::createOne(['email' => 'other@example.com']);

        ScheduledTaskFactory::createOne(['owner' => $owner, 'title' => 'Owner task']);
        ScheduledTaskFactory::createOne(['owner' => $other, 'title' => 'Other task']);

        [, $text] = $this->runStatusCommand(owner: 'filter@example.com');

        self::assertStringContainsString('Owner task', $text);
        self::assertStringNotContainsString('Other task', $text);
    }

    public function testUnknownOwnerReturnsFailure(): void
    {
        [$exitCode, $text] = $this->runStatusCommand(owner: 'nobody@example.com');

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('No user found', $text);
    }

    public function testDueFilterShowsOnlyDueTasks(): void
    {
        // A task with nextRunAt in the past is considered "due".
        ScheduledTaskFactory::createOne([
            'title' => 'Due task',
            'active' => true,
            'nextRunAt' => new \DateTimeImmutable('-1 hour'),
        ]);

        // A task without nextRunAt (future / inactive) is not due.
        ScheduledTaskFactory::createOne([
            'title' => 'Future task',
            'active' => true,
            'nextRunAt' => new \DateTimeImmutable('+1 hour'),
        ]);

        [, $text] = $this->runStatusCommand(due: true);

        self::assertStringContainsString('Due task', $text);
        self::assertStringNotContainsString('Future task', $text);
    }
}
