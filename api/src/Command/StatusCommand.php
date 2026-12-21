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

use App\Health\HealthChecker;
use App\Health\HeartbeatRepository;
use App\Health\QueueStats;
use App\Repository\ScheduledTaskRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'ada:status',
    description: 'Is the instance healthy? The checks, the workers, the queues and the recurring jobs; exits with 1 when it is not',
)]
final readonly class StatusCommand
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

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Print the state as JSON, for a script')]
        bool $json = false,
    ): int {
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

        $state = [
            'ok' => $report->ok(),
            'version' => $this->version ?: 'dev',
            'checks' => $report->toArray(),
            'processes' => $processes,
            'queues' => $this->queues->depths(),
            'failed' => $this->queues->failedByClass(),
            'jobs' => $jobs,
            'late_tasks' => \count($this->tasks->findDue($now->modify(self::LATE_AFTER))),
        ];

        if ($json) {
            $io->writeln(json_encode($state, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
        } else {
            $this->render($io, $state);
        }

        return $report->ok() ? Command::SUCCESS : Command::FAILURE;
    }

    /** @param array<string, mixed> $state */
    private function render(SymfonyStyle $io, array $state): void
    {
        $io->title(\sprintf('Ada %s — %s', $state['version'], $state['ok'] ? 'healthy' : 'NOT healthy'));

        $io->section('Checks');
        $io->table(['Check', 'State', 'Detail'], array_map(static fn (array $c): array => [$c['name'], $c['ok'] ? 'ok' : 'FAIL', $c['detail']], $state['checks']));

        $io->section('Workers and listeners');
        $io->table(['Kind', 'Host', 'Serves', 'State', 'Last beat', 'Busy for'], array_map(static fn (array $p): array => [
            $p['kind'], $p['host'], $p['detail'], $p['alive'] ? 'alive' : 'DEAD', $p['beat_seconds_ago'].' s ago', null === $p['busy_for_seconds'] ? '' : $p['busy_for_seconds'].' s',
        ], $state['processes']));

        $io->section('Queues');
        $io->table(['Queue', 'Messages'], array_map(static fn (string $q, int $n): array => [$q, $n], array_keys($state['queues']), $state['queues']));
        if ([] !== $state['failed']) {
            $io->warning(['Failed messages, by class:', ...array_map(static fn (string $c, int $n): string => \sprintf('%s: %d', $c, $n), array_keys($state['failed']), $state['failed'])]);
        }

        $io->section('Recurring jobs');
        $io->table(['Job', 'Last run', 'Last failure'], array_map(static fn (array $j): array => [$j['name'], $j['last_run_seconds_ago'].' s ago', $j['last_failure'] ?? '—'], $state['jobs']));

        if ($state['late_tasks'] > 0) {
            $io->warning(\sprintf('%d scheduled task(s) are overdue: see ada:schedule:status --due.', $state['late_tasks']));
        }
    }
}
