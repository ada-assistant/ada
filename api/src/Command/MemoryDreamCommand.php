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

use App\Memory\MemoryDreamer;
use App\Memory\MemoryMaintenanceGuard;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:memory:dream',
    description: 'Reflect on a user\'s recent conversations together with their memory: what was missed, what changed, what keeps coming back',
)]
final readonly class MemoryDreamCommand
{
    public function __construct(
        private MemoryDreamer $dreamer,
        private UserRepository $userRepository,
        private MemoryMaintenanceGuard $guard,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'The owner to reflect on, by email address')]
        string $owner = '',
        #[Option(description: 'Print what would be added, corrected or inferred and write nothing (the model is still called)')]
        bool $dryRun = false,
        #[Option(description: 'Read every conversation again, not only those since the last reflection')]
        bool $full = false,
    ): int {
        $user = '' !== $owner ? $this->userRepository->findOneByEmail($owner) : null;

        if (null === $user) {
            $io->error('' === $owner ? 'Pass the owner with --owner=<email>.' : \sprintf('No user found with email "%s".', $owner));

            return Command::FAILURE;
        }

        $id = (int) $user->getId();

        if (!$this->guard->claim($id)) {
            $io->error('This user\'s memory is being processed right now; try again later.');

            return Command::FAILURE;
        }

        try {
            $report = $this->dreamer->dream($user, $dryRun, $full);
        } finally {
            $this->guard->release($id);
        }

        if ($dryRun) {
            $io->note('Dry run: the model was called so you can judge its proposals, but nothing was written.');
        }

        foreach ($report['plan'] as $entry) {
            $io->writeln(\sprintf('[%s] %s  (from %s)', $entry['op'], $entry['text'], $entry['from']));

            if (null !== $entry['replaces']) {
                $io->writeln(\sprintf('    replaces: %s', $entry['replaces']));
            }
        }

        $io->success(\sprintf(
            '%d conversation(s) read: %d added, %d corrected, %d inferred, %d proposal(s) refused.',
            $report['conversations'],
            $report['added'],
            $report['corrected'],
            $report['patterns'],
            $report['refused'],
        ));

        return Command::SUCCESS;
    }
}
