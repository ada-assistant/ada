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

use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:memory:reset',
    description: 'Delete a user\'s themes, facts and inbox, and rewind their conversations so ada:memory:maintenance reads them again',
)]
final readonly class MemoryResetCommand
{
    public function __construct(
        private UserRepository $userRepository,
        private MemoryThemeRepository $themeRepository,
        private MemoryRepository $memoryRepository,
        private ConversationRepository $conversationRepository,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'The owner whose memory is reset, by email address')]
        string $owner = '',
        #[Option(description: 'Do not ask for confirmation')]
        bool $force = false,
    ): int {
        $user = '' !== $owner ? $this->userRepository->findOneByEmail($owner) : null;

        if (null === $user) {
            $io->error('' === $owner ? 'Pass the owner with --owner=<email>.' : \sprintf('No user found with email "%s".', $owner));

            return Command::FAILURE;
        }

        if (!$force && !$io->confirm(\sprintf('Delete every theme, fact and pending souvenir of %s? Facts typed by hand are lost too.', $owner), false)) {
            $io->note('Nothing was deleted.');

            return Command::SUCCESS;
        }

        $themes = $this->themeRepository->deleteByOwner($user);
        $inbox = $this->memoryRepository->deleteByOwner($user);
        $conversations = $this->conversationRepository->resetConsolidationMarks($user);
        $this->conversationRepository->forgetMemorySnapshots($user);

        $io->success(\sprintf(
            '%d theme(s) and %d pending souvenir(s) deleted, %d conversation(s) rewound. Run: ada:memory:maintenance --owner=%s --until-done',
            $themes,
            $inbox,
            $conversations,
            $owner,
        ));

        return Command::SUCCESS;
    }
}
