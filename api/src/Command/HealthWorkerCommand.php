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

use App\Health\HeartbeatRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:health:worker',
    description: 'Healthcheck of a worker container: fails unless every worker and listener of this host is alive',
)]
final readonly class HealthWorkerCommand
{
    public function __construct(
        private HeartbeatRepository $heartbeats,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $host = (string) gethostname();
        $mine = [];

        foreach ($this->heartbeats->all() as $row) {
            $parts = $row->parts();
            if (null !== $parts && $host === $parts['host']) {
                $mine[] = $row;
            }
        }

        if ([] === $mine) {
            $io->error('No worker of this host has written a heartbeat.');

            return Command::FAILURE;
        }

        $dead = array_filter($mine, static fn ($row): bool => !$row->isAlive($now));
        foreach ($dead as $row) {
            $io->error(\sprintf('%s has not beaten since %s.', $row->name, $row->beatAt->format('H:i:s')));
        }

        return [] === $dead ? Command::SUCCESS : Command::FAILURE;
    }
}
