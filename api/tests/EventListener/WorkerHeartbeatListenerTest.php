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

namespace App\Tests\EventListener;

use App\EventListener\WorkerHeartbeatListener;
use App\Health\HeartbeatRepository;
use App\Message\RunDueScheduledTasks;
use App\Message\UserMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

final class WorkerHeartbeatListenerTest extends TestCase
{
    private MockClock $clock;
    private Worker $worker;
    private string $name;
    private RecordingHeartbeats $heartbeats;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-21 10:00:00');
        $this->worker = new Worker(['scheduler_tasks' => new InMemoryTransport(), 'background' => new InMemoryTransport()], new MessageBus());
        $this->name = \sprintf('worker:%s:background,scheduler_tasks', gethostname());
        $this->heartbeats = new RecordingHeartbeats();
    }

    private function started(?LoggerInterface $logger = null): WorkerHeartbeatListener
    {
        $listener = new WorkerHeartbeatListener($this->heartbeats, $this->clock, $logger ?? $this->createStub(LoggerInterface::class));
        $listener->onStarted(new WorkerStartedEvent($this->worker));
        $this->heartbeats->calls = [];

        return $listener;
    }

    public function testTheNameComesFromTheHostAndTheSortedTransports(): void
    {
        $listener = new WorkerHeartbeatListener($this->heartbeats, $this->clock, $this->createStub(LoggerInterface::class));

        $listener->onStarted(new WorkerStartedEvent($this->worker));

        self::assertSame([['markFree', $this->name]], $this->heartbeats->calls);
    }

    public function testTheLoopBeatsAtMostEveryTwentySeconds(): void
    {
        $listener = $this->started();

        foreach ([5, 16, 10, 11] as $seconds) {
            $this->clock->sleep($seconds);
            $listener->onRunning(new WorkerRunningEvent($this->worker, true));
        }

        // the start wrote at t=0: t=5 is too soon, t=21 beats, t=31 is too soon, t=42 beats
        self::assertSame([['beat', $this->name], ['beat', $this->name]], $this->heartbeats->calls);
    }

    public function testBusyFromTheFirstMessageUntilTheLastOneIsDone(): void
    {
        $listener = $this->started();
        $envelope = new Envelope(new UserMessage('hello', 1));

        $listener->onReceived(new WorkerMessageReceivedEvent($envelope, 'chat'));
        $listener->onReceived(new WorkerMessageReceivedEvent($envelope, 'chat'));
        $listener->onHandled(new WorkerMessageHandledEvent($envelope, 'chat'));

        self::assertSame([['markBusy', $this->name], ['beat', $this->name]], $this->heartbeats->calls, 'one turn is still running');

        $this->heartbeats->calls = [];
        $listener->onHandled(new WorkerMessageHandledEvent($envelope, 'chat'));

        self::assertSame([['markFree', $this->name]], $this->heartbeats->calls);
    }

    public function testARecurringJobIsRecordedWithItsOutcomeAndAChatTurnIsNot(): void
    {
        $listener = $this->started();
        $job = new Envelope(new RunDueScheduledTasks());

        $listener->onHandled(new WorkerMessageHandledEvent($job, 'background'));
        $listener->onFailed(new WorkerMessageFailedEvent($job, 'background', new \RuntimeException('boom')));
        $listener->onHandled(new WorkerMessageHandledEvent(new Envelope(new UserMessage('hello', 1)), 'chat'));

        $jobs = array_values(array_filter($this->heartbeats->calls, static fn (array $c): bool => 'markJob' === $c[0]));
        self::assertSame([['markJob', 'job:RunDueScheduledTasks', false], ['markJob', 'job:RunDueScheduledTasks', true]], $jobs);
    }

    public function testAStoppedWorkerRemovesItsRow(): void
    {
        $listener = $this->started();

        $listener->onStopped(new WorkerStoppedEvent($this->worker));

        self::assertSame([['delete', $this->name]], $this->heartbeats->calls);
    }

    public function testAHeartbeatThatCannotBeWrittenIsLoggedNeverThrown(): void
    {
        $this->heartbeats->failWith = new \RuntimeException('database is down');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $listener = new WorkerHeartbeatListener($this->heartbeats, $this->clock, $logger);

        $listener->onStarted(new WorkerStartedEvent($this->worker));
    }
}

/** keeps the calls instead of writing them */
final class RecordingHeartbeats extends HeartbeatRepository
{
    /** @var list<array<int, mixed>> */
    public array $calls = [];
    public ?\Throwable $failWith = null;

    public function __construct()
    {
    }

    public function beat(string $name, \DateTimeImmutable $now): void
    {
        $this->record(['beat', $name]);
    }

    public function markBusy(string $name, \DateTimeImmutable $now): void
    {
        $this->record(['markBusy', $name]);
    }

    public function markFree(string $name, \DateTimeImmutable $now): void
    {
        $this->record(['markFree', $name]);
    }

    public function markJob(string $name, \DateTimeImmutable $now, bool $failed): void
    {
        $this->record(['markJob', $name, $failed]);
    }

    public function delete(string $name): void
    {
        $this->record(['delete', $name]);
    }

    /** @param array<int, mixed> $call */
    private function record(array $call): void
    {
        if (null !== $this->failWith) {
            throw $this->failWith;
        }

        $this->calls[] = $call;
    }
}
