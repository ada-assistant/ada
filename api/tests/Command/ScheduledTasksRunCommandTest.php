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

use App\Command\ScheduledTasksRunCommand;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduledTaskDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[AllowMockObjectsWithoutExpectations]
final class ScheduledTasksRunCommandTest extends TestCase
{
    private ScheduledTaskRepository&Stub $repository;
    private MessageBusInterface&MockObject $bus;

    protected function setUp(): void
    {
        $this->repository = $this->createStub(ScheduledTaskRepository::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
    }

    public function testItReportsWhenNothingIsDue(): void
    {
        $this->repository->method('findDue')->willReturn([]);
        $this->bus->expects(self::never())->method('dispatch');

        [$exitCode, $text] = $this->runCommand();

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No due scheduled tasks found.', $text);
    }

    public function testItDispatchesEveryDueTask(): void
    {
        $this->repository->method('findDue')->willReturn([$this->task(1, 'Morning digest'), $this->task(2, 'Weekly review')]);
        $this->bus->expects(self::exactly(2))->method('dispatch')->willReturn(new Envelope(new RunScheduledTask(0)));

        [$exitCode, $text] = $this->runCommand();

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Dispatched: Morning digest (id=1)', $text);
        self::assertStringContainsString('Dispatched: Weekly review (id=2)', $text);
        self::assertStringContainsString('2 task(s) dispatched successfully.', $text);
    }

    public function testAFailedDispatchMakesTheCommandFail(): void
    {
        $this->repository->method('findDue')->willReturn([$this->task(1, 'Broken task')]);
        $this->bus->method('dispatch')->willThrowException(new \RuntimeException('transport down'));

        [$exitCode, $text] = $this->runCommand();

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Failed: Broken task', $text);
        self::assertStringContainsString('transport down', $text);
    }

    /**
     * @return array{int, string}
     */
    private function runCommand(): array
    {
        $command = new ScheduledTasksRunCommand(new ScheduledTaskDispatcher(
            $this->repository,
            new ScheduleComputer(),
            $this->createStub(EntityManagerInterface::class),
            $this->bus,
        ));
        $output = new BufferedOutput();

        $exitCode = $command(new SymfonyStyle(new ArrayInput([]), $output));

        return [$exitCode, $output->fetch()];
    }

    private function task(int $id, string $title): ScheduledTask
    {
        $runAt = new \DateTimeImmutable('-1 minute');
        $task = (new ScheduledTask())->setOwner(new User())->setTitle($title)->setPrompt('Prompt')->setActive(true)->setRunAt($runAt)->setNextRunAt($runAt);
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, $id);

        return $task;
    }
}
