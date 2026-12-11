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

namespace App\Tests\Schedule\Trigger;

use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Message\RunScheduledTask;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\Trigger\TriggerGuard;
use App\Schedule\Trigger\TriggerInterface;
use App\Schedule\Trigger\TriggerPoll;
use App\Schedule\Trigger\TriggerPoller;
use App\Schedule\Trigger\TriggerSourceMissingException;
use App\Security\SecretCipher;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[AllowMockObjectsWithoutExpectations]
final class TriggerPollerTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    /** @var list<RunScheduledTask> */
    private array $dispatched = [];

    private ScheduledTaskRepository&MockObject $tasks;

    private TriggerGuard&MockObject $guard;

    private SecretCipher $cipher;

    protected function setUp(): void
    {
        $this->cipher = new SecretCipher(str_repeat('k', 32));
        $this->tasks = $this->createMock(ScheduledTaskRepository::class);
        $this->tasks->method('persistTriggerCursor')->willReturnCallback(function (ScheduledTask $task, ?array $cursor): void {
            $this->calls[] = 'cursor';
            $task->setTriggerCursor($cursor);
        });
        $this->guard = $this->createMock(TriggerGuard::class);
        $this->guard->method('allow')->willReturn(true);
    }

    /**
     * @param \Closure(ScheduledTask): TriggerPoll $poll
     */
    private function poller(\Closure $poll, ?RecordingLogger $logger = null): TriggerPoller
    {
        $trigger = new class($poll) implements TriggerInterface {
            /**
             * @param \Closure(ScheduledTask): TriggerPoll $poll
             */
            public function __construct(private readonly \Closure $poll)
            {
            }

            public function type(): TaskTrigger
            {
                return TaskTrigger::FEED;
            }

            public function poll(ScheduledTask $task, \DateTimeImmutable $now): TriggerPoll
            {
                return ($this->poll)($task);
            }
        };

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunScheduledTask $message): Envelope {
            $this->calls[] = 'dispatch';
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return new TriggerPoller([$trigger], $this->tasks, $this->guard, $this->cipher, $bus, $logger ?? new RecordingLogger());
    }

    private function task(int $id): ScheduledTask
    {
        $task = (new ScheduledTask())->setOwner(new User())->setTriggerType(TaskTrigger::FEED);
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, $id);

        return $task;
    }

    public function testTheCursorIsWrittenBeforeTheRunIsDispatched(): void
    {
        $this->tasks->method('findPollable')->willReturn([$this->task(7)]);
        $now = new \DateTimeImmutable('2026-12-10T09:00:00.123456+00:00');

        $started = $this->poller(static fn (): TriggerPoll => new TriggerPoll(['feeds' => ['f1' => ['a']]], 'New articles (1)'))->poll($now);

        self::assertSame(1, $started);
        self::assertSame(['cursor', 'dispatch'], $this->calls);
        self::assertSame(7, $this->dispatched[0]->taskId);
        self::assertSame(TaskTrigger::FEED, $this->dispatched[0]->trigger);
        self::assertSame('2026-12-10T09:00:00.000000', $this->dispatched[0]->scheduledFor?->format('Y-m-d\TH:i:s.u'));
        self::assertNotSame('New articles (1)', $this->dispatched[0]->payload);
        self::assertSame('New articles (1)', $this->cipher->decrypt((string) $this->dispatched[0]->payload));
    }

    public function testNothingNewMovesTheCursorAndStartsNothing(): void
    {
        $this->tasks->method('findPollable')->willReturn([$this->task(7)]);

        $started = $this->poller(static fn (): TriggerPoll => new TriggerPoll(['feeds' => ['f1' => ['a']]]))->poll(new \DateTimeImmutable());

        self::assertSame(0, $started);
        self::assertSame(['cursor'], $this->calls);
    }

    public function testTwoPassesInARowStartOneRun(): void
    {
        $task = $this->task(7);
        $this->tasks->method('findPollable')->willReturn([$task]);
        $poller = $this->poller(static fn (ScheduledTask $task): TriggerPoll => null === $task->getTriggerCursor()
            ? new TriggerPoll(['seen' => true], 'news')
            : new TriggerPoll(['seen' => true]));

        $poller->poll(new \DateTimeImmutable());
        $poller->poll(new \DateTimeImmutable());

        self::assertCount(1, $this->dispatched);
        self::assertSame(['cursor', 'dispatch'], $this->calls);
    }

    public function testAFailingTaskDoesNotStopTheOthers(): void
    {
        $this->tasks->method('findPollable')->willReturn([$this->task(1), $this->task(2)]);
        $logger = new RecordingLogger();

        $started = $this->poller(static fn (ScheduledTask $task): TriggerPoll => 1 === $task->getId() ? throw new \RuntimeException('boom') : new TriggerPoll([], 'news'), $logger)->poll(new \DateTimeImmutable());

        self::assertSame(1, $started);
        self::assertSame(2, $this->dispatched[0]->taskId);
    }

    public function testPastTheDailyCeilingNothingIsDispatched(): void
    {
        $this->tasks->method('findPollable')->willReturn([$this->task(7)]);
        $this->guard = $this->createMock(TriggerGuard::class);
        $this->guard->expects($this->once())->method('allow')->willReturn(false);

        $started = $this->poller(static fn (): TriggerPoll => new TriggerPoll(['x' => 1], 'news'))->poll(new \DateTimeImmutable());

        self::assertSame(0, $started);
        self::assertSame(['cursor'], $this->calls);
    }

    public function testATaskWhoseSourceIsGoneIsSwitchedOff(): void
    {
        $task = $this->task(7);
        $this->tasks->method('findPollable')->willReturn([$task]);
        $this->guard->expects($this->once())->method('suspend')->with($task, TriggerGuard::REASON_SOURCE_MISSING);

        $started = $this->poller(static fn (): TriggerPoll => throw new TriggerSourceMissingException('gone'))->poll(new \DateTimeImmutable());

        self::assertSame(0, $started);
    }
}
