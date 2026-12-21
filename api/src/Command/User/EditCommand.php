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
use App\User\UserChanges;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:user:edit', description: 'Edit a user: name, email, blocked state, role, token quotas, authenticator app')]
final readonly class EditCommand
{
    public function __construct(
        private UserRepository $users,
        private UserAdministration $administration,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the user to edit')] string $email,
        #[Option(name: 'email', description: 'New email address')] ?string $newEmail = null,
        #[Option(description: 'First name')] ?string $first = null,
        #[Option(description: 'Last name')] ?string $last = null,
        #[Option(description: 'Block the user')] bool $block = false,
        #[Option(description: 'Unblock the user')] bool $unblock = false,
        #[Option(description: 'Monthly input token quota')] ?int $inputQuota = null,
        #[Option(description: 'Monthly output token quota')] ?int $outputQuota = null,
        #[Option(description: 'Remove the authenticator app (a lost phone and no recovery code left)')] bool $disableTotp = false,
        #[Option(description: 'Make the user an administrator')] bool $admin = false,
        #[Option(description: 'Take the administrator role away')] bool $noAdmin = false,
    ): int {
        $user = $this->users->findOneByEmail(trim($email));
        if (null === $user) {
            $io->error(\sprintf('No user with the email "%s".', $email));

            return Command::FAILURE;
        }
        if ($block && $unblock) {
            $io->error('--block and --unblock are mutually exclusive.');

            return Command::FAILURE;
        }
        if ($admin && $noAdmin) {
            $io->error('--admin and --no-admin are mutually exclusive.');

            return Command::FAILURE;
        }

        $changes = new UserChanges($newEmail, $first, $last, $inputQuota, $outputQuota);
        if ($changes->isEmpty() && !$block && !$unblock && !$disableTotp && !$admin && !$noAdmin) {
            $io->error('Nothing to change: pass at least one option.');

            return Command::FAILURE;
        }

        try {
            if (!$changes->isEmpty()) {
                $this->administration->update($user, $changes);
            }
            if ($admin || $noAdmin) {
                $this->administration->setAdmin($user, $admin);
            }
            if ($block) {
                $this->administration->block($user);
            }
            if ($unblock) {
                $this->administration->unblock($user);
            }
            if ($disableTotp) {
                $this->administration->disableTotp($user);
            }
        } catch (UserAdministrationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('User updated: %s', $user->getEmail()));

        return Command::SUCCESS;
    }
}
