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

namespace App\EventListener;

use App\Health\HeartbeatRepository;
use App\Message\PollTaskTriggers;
use App\Message\PurgeExpiredDeviceAuthorizations;
use App\Message\PurgeExpiredDeviceRpcCalls;
use App\Message\PurgeFailedMessages;
use App\Message\PurgeMemoryArchive;
use App\Message\PurgeOldAuditEvents;
use App\Message\PurgeOldKnownBrowsers;
use App\Message\PurgeOldNotifications;
use App\Message\PurgeOldUsageRecords;
use App\Message\PurgeStaleHeartbeats;
use App\Message\PurgeTemporaryConversations;
use App\Message\RunBackup;
use App\Message\RunDailyMemoryMaintenance;
use App\Message\RunDueScheduledTasks;
use App\Message\RunMemoryDream;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Worker;

/**
 * Tells the database that a worker is alive, busy, and which recurring jobs it ran (read by HealthChecker). Never
 * fatal: a heartbeat that cannot be written is a line in the log, not a reason to stop consuming. The listener lives
 * as long as the worker, so its fields are that worker's own state.
 */
final class WorkerHeartbeatListener
{
    private const int BEAT_EVERY = 20;

    /** the recurring messages whose last run is worth knowing: what the schedulers send */
    private const array JOBS = [
        RunDueScheduledTasks::class,
        PollTaskTriggers::class,
        RunDailyMemoryMaintenance::class,
        RunMemoryDream::class,
        PurgeExpiredDeviceAuthorizations::class,
        PurgeExpiredDeviceRpcCalls::class,
        PurgeOldNotifications::class,
        PurgeOldUsageRecords::class,
        PurgeMemoryArchive::class,
        PurgeTemporaryConversations::class,
        PurgeStaleHeartbeats::class,
        PurgeOldAuditEvents::class,
        PurgeOldKnownBrowsers::class,
        PurgeFailedMessages::class,
        RunBackup::class,
    ];

    private ?string $name = null;
    private ?int $lastBeat = null;
    private int $inFlight = 0;

    public function __construct(
        private readonly HeartbeatRepository $heartbeats,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function workerName(Worker $worker): string
    {
        $transports = $worker->getMetadata()->getTransportNames();
        sort($transports);

        return \sprintf('worker:%s:%s', (string) gethostname(), implode(',', $transports));
    }

    #[AsEventListener]
    public function onStarted(WorkerStartedEvent $event): void
    {
        $this->name = self::workerName($event->getWorker());
        $this->inFlight = 0;
        $this->write(fn (\DateTimeImmutable $now) => $this->heartbeats->markFree((string) $this->name, $now));
    }

    #[AsEventListener]
    public function onRunning(WorkerRunningEvent $event): void
    {
        $now = $this->clock->now()->getTimestamp();
        if (null === $this->name || (null !== $this->lastBeat && $now - $this->lastBeat < self::BEAT_EVERY)) {
            return;
        }

        $this->write(fn (\DateTimeImmutable $at) => $this->heartbeats->beat((string) $this->name, $at));
    }

    #[AsEventListener]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        if (null === $this->name) {
            return;
        }

        // with --concurrency several turns are in flight: busy until the last one is done
        if (1 === ++$this->inFlight) {
            $this->write(fn (\DateTimeImmutable $now) => $this->heartbeats->markBusy((string) $this->name, $now));
        }
    }

    #[AsEventListener]
    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->finished($event->getEnvelope()->getMessage(), false);
    }

    #[AsEventListener]
    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $this->finished($event->getEnvelope()->getMessage(), true);
    }

    #[AsEventListener]
    public function onStopped(WorkerStoppedEvent $event): void
    {
        if (null === $this->name) {
            return;
        }

        try {
            $this->heartbeats->delete($this->name);
        } catch (\Throwable $e) {
            $this->logger->warning('A worker could not remove its heartbeat.', ['exception' => $e]);
        }
        $this->name = null;
    }

    private function finished(object $message, bool $failed): void
    {
        if (null === $this->name) {
            return;
        }

        $this->inFlight = max(0, $this->inFlight - 1);

        $this->write(function (\DateTimeImmutable $now) use ($message, $failed): void {
            if (\in_array($message::class, self::JOBS, true)) {
                $this->heartbeats->markJob('job:'.(new \ReflectionClass($message))->getShortName(), $now, $failed);
            }

            0 === $this->inFlight ? $this->heartbeats->markFree((string) $this->name, $now) : $this->heartbeats->beat((string) $this->name, $now);
        });
    }

    /** @param callable(\DateTimeImmutable): void $write */
    private function write(callable $write): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        try {
            $write($now);
            $this->lastBeat = $now->getTimestamp();
        } catch (\Throwable $e) {
            $this->logger->warning('A worker could not write its heartbeat.', ['exception' => $e]);
        }
    }
}
