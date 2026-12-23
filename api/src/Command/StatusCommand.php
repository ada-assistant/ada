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

use App\Health\InstanceStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:status',
    description: 'Is the instance healthy? The checks, the workers, the queues and the recurring jobs; exits with 1 when it is not',
)]
final readonly class StatusCommand
{
    public function __construct(private InstanceStatus $status)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Print the state as JSON, for a script')]
        bool $json = false,
    ): int {
        $state = $this->status->collect();

        if ($json) {
            $io->writeln(json_encode($state, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
        } else {
            $this->render($io, $state);
        }

        return $state['ok'] ? Command::SUCCESS : Command::FAILURE;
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
