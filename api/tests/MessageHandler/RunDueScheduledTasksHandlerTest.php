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

namespace App\Tests\MessageHandler;

use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Mercure\UserEventPublisher;
use App\Message\RunDueScheduledTasks;
use App\Message\RunScheduledTask;
use App\MessageHandler\RunDueScheduledTasksHandler;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use App\Repository\UserRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduledTaskDispatcher;
use App\Schedule\StaleRunReaper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RunDueScheduledTasksHandlerTest extends TestCase
{
    private ScheduledTaskRepository&Stub $repository;
    private EntityManagerInterface&Stub $em;
    private MessageBusInterface&MockObject $messageBus;
    private LoggerInterface&MockObject $logger;
    private RunDueScheduledTasksHandler $handler;

    protected function setUp(): void
    {
        $this->repository = $this->createStub(ScheduledTaskRepository::class);
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        // Real reaper over a stub repository: failStaleRunning() returns 0, so the
        // reaper is a no-op here and never touches the handler's own logger mock.
        $reaper = new StaleRunReaper(
            $this->createStub(ScheduledTaskRunRepository::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(UserEventPublisher::class),
            $this->createStub(UserRepository::class),
        );

        $this->handler = new RunDueScheduledTasksHandler(
            new ScheduledTaskDispatcher(
                $this->repository,
                new ScheduleComputer(),
                $this->em,
                $this->messageBus,
            ),
            $reaper,
            $this->logger,
        );
    }

    private function makeTask(int $id, bool $recurring = true): ScheduledTask
    {
        $task = (new ScheduledTask())
            ->setOwner(new User())
            ->setTitle('Task '.$id)
            ->setPrompt('Prompt')
            ->setActive(true);

        if ($recurring) {
            $task->setCronExpression('* * * * *')
                ->setNextRunAt(new \DateTimeImmutable('-1 minute'));
        } else {
            $runAt = new \DateTimeImmutable('-1 minute');
            $task->setRunAt($runAt)
                ->setNextRunAt($runAt);
        }

        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, $id);

        return $task;
    }

    // -------------------------------------------------------------------------
    // Dispatch count
    // -------------------------------------------------------------------------

    public function testNoDueTasks(): void
    {
        $this->repository->method('findDue')->willReturn([]);
        $this->messageBus->expects($this->never())->method('dispatch');
        $this->logger->expects($this->never())->method('error');

        ($this->handler)(new RunDueScheduledTasks());
    }

    public function testDispatchesForEachDueTask(): void
    {
        $tasks = [$this->makeTask(1), $this->makeTask(2), $this->makeTask(3)];
        $this->repository->method('findDue')->willReturn($tasks);

        $this->messageBus->expects($this->exactly(3))->method('dispatch')->willReturn(new Envelope(new RunScheduledTask(0)));
        $this->logger->expects($this->never())->method('error');

        ($this->handler)(new RunDueScheduledTasks());
    }

    // -------------------------------------------------------------------------
    // Recurring task: nextRunAt is advanced
    // -------------------------------------------------------------------------

    public function testRecurringTaskNextRunAtIsAdvanced(): void
    {
        $task = $this->makeTask(1, true);
        $originalNextRunAt = $task->getNextRunAt();

        $this->repository->method('findDue')->willReturn([$task]);
        $this->messageBus->expects($this->once())->method('dispatch')->willReturn(new Envelope(new RunScheduledTask(0)));
        $this->logger->expects($this->never())->method('error');

        ($this->handler)(new RunDueScheduledTasks());

        $this->assertNotNull($task->getNextRunAt());
        $this->assertNotSame($originalNextRunAt, $task->getNextRunAt());
        $this->assertTrue($task->isActive());
    }

    public function testRecurringTaskLastRunAtIsSet(): void
    {
        $task = $this->makeTask(1, true);
        $before = new \DateTimeImmutable();

        $this->repository->method('findDue')->willReturn([$task]);
        $this->messageBus->expects($this->once())->method('dispatch')->willReturn(new Envelope(new RunScheduledTask(0)));
        $this->logger->expects($this->never())->method('error');

        ($this->handler)(new RunDueScheduledTasks());

        $this->assertNotNull($task->getLastRunAt());
        $this->assertGreaterThanOrEqual($before, $task->getLastRunAt());
    }

    // -------------------------------------------------------------------------
    // One-off task: deactivated after run
    // -------------------------------------------------------------------------

    public function testOneOffTaskIsDeactivatedAfterRun(): void
    {
        $task = $this->makeTask(1, false);
        $this->repository->method('findDue')->willReturn([$task]);
        $this->messageBus->expects($this->once())->method('dispatch')->willReturn(new Envelope(new RunScheduledTask(0)));
        $this->logger->expects($this->never())->method('error');

        ($this->handler)(new RunDueScheduledTasks());

        $this->assertFalse($task->isActive());
        $this->assertNull($task->getNextRunAt());
    }

    // -------------------------------------------------------------------------
    // Error isolation: one failing task must not block others
    // -------------------------------------------------------------------------

    public function testOneFailingTaskDoesNotBlockOthers(): void
    {
        $good1 = $this->makeTask(1);
        $bad = $this->makeTask(2);
        $good2 = $this->makeTask(3);

        // Remove the ID from $bad so dispatch throws for it.
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($bad, null);

        $this->repository->method('findDue')->willReturn([$good1, $bad, $good2]);

        // Expect at least 2 dispatches (good1 and good2 succeed).
        $this->messageBus->expects($this->atLeast(2))
            ->method('dispatch')
            ->willReturn(new Envelope(new RunScheduledTask(0)));

        $this->logger->expects($this->once())->method('error');

        ($this->handler)(new RunDueScheduledTasks());
    }

    // -------------------------------------------------------------------------
    // Advance before dispatch (double-execution prevention)
    // -------------------------------------------------------------------------

    public function testNextRunAtIsAdvancedBeforeDispatch(): void
    {
        $task = $this->makeTask(1, true);
        $originalNextRunAt = $task->getNextRunAt();

        $this->repository->method('findDue')->willReturn([$task]);
        $this->logger->expects($this->never())->method('error');

        // Capture the nextRunAt at dispatch time.
        $nextRunAtAtDispatch = null;
        $this->messageBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function () use ($task, &$nextRunAtAtDispatch): Envelope {
                $nextRunAtAtDispatch = $task->getNextRunAt();

                return new Envelope(new RunScheduledTask($task->getId() ?? 0));
            });

        ($this->handler)(new RunDueScheduledTasks());

        // nextRunAt must have been advanced before dispatch was called.
        $this->assertNotSame($originalNextRunAt, $nextRunAtAtDispatch);
    }
}
