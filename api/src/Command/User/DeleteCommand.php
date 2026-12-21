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

namespace App\Command\User;

use App\Repository\UserRepository;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:user:delete', description: 'Delete a user with their conversations, memory, devices and every other trace')]
final readonly class DeleteCommand
{
    public function __construct(
        private UserRepository $users,
        private UserAdministration $administration,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the user to delete')] string $email,
        #[Option(description: 'Skip the confirmation')] bool $force = false,
    ): int {
        $user = $this->users->findOneByEmail(trim($email));
        if (null === $user) {
            $io->error(\sprintf('No user with the email "%s".', $email));

            return Command::FAILURE;
        }

        if (!$force && !$io->confirm(\sprintf('Delete %s and everything they own? This cannot be undone.', $user->getEmail()), false)) {
            $io->writeln('Aborted.');

            return Command::FAILURE;
        }

        try {
            $this->administration->delete($user);
        } catch (UserAdministrationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('User deleted: %s', $email));

        return Command::SUCCESS;
    }
}
