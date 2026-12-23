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

namespace App\Health;

use App\Repository\ScheduledTaskRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What `ada:status` prints and the status page of the administration shows: counts, names and ages,
 * never what a message or a task holds.
 */
readonly class InstanceStatus
{
    // a task due for longer than this was not picked up by the scheduler, which runs every minute
    private const string LATE_AFTER = '-3 minutes';

    public function __construct(
        private HealthChecker $checker,
        private HeartbeatRepository $heartbeats,
        private QueueStats $queues,
        private ScheduledTaskRepository $tasks,
        private ClockInterface $clock,
        #[Autowire('%ada.version%')]
        private ?string $version,
    ) {
    }

    /**
     * @return array{
     *     ok: bool,
     *     version: string,
     *     checks: list<array{name: string, ok: bool, detail: string}>,
     *     processes: list<array{kind: string, host: string, detail: string, alive: bool, beat_seconds_ago: int, busy_for_seconds: int|null}>,
     *     queues: array<string, int>,
     *     failed: array<string, int>,
     *     jobs: list<array{name: string, last_run_seconds_ago: int, last_failure: string|null}>,
     *     late_tasks: int,
     * }
     */
    public function collect(): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $report = $this->checker->full();

        $processes = [];
        $jobs = [];
        foreach ($this->heartbeats->all() as $row) {
            if (str_starts_with($row->name, 'job:')) {
                $jobs[] = [
                    'name' => substr($row->name, 4),
                    'last_run_seconds_ago' => $now->getTimestamp() - $row->beatAt->getTimestamp(),
                    'last_failure' => $row->failedAt?->format(\DATE_ATOM),
                ];
            } elseif (null !== ($parts = $row->parts())) {
                $processes[] = [
                    'kind' => $parts['kind'],
                    'host' => $parts['host'],
                    'detail' => $parts['detail'],
                    'alive' => $row->isAlive($now),
                    'beat_seconds_ago' => $now->getTimestamp() - $row->beatAt->getTimestamp(),
                    'busy_for_seconds' => null === $row->busySince ? null : $now->getTimestamp() - $row->busySince->getTimestamp(),
                ];
            }
        }

        return [
            'ok' => $report->ok(),
            'version' => $this->version ?: 'dev',
            'checks' => array_values($report->toArray()),
            'processes' => $processes,
            'queues' => $this->queues->depths(),
            'failed' => $this->queues->failedByClass(),
            'jobs' => $jobs,
            'late_tasks' => \count($this->tasks->findDue($now->modify(self::LATE_AFTER))),
        ];
    }
}
