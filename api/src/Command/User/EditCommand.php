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
use App\Security\Totp\TotpManager;
use App\Security\WebSessionRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:user:edit', description: 'Edit a user: name, email, blocked state, token quotas, authenticator app')]
final readonly class EditCommand
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $users,
        private TotpManager $totp,
        private WebSessionRegistry $sessions,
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
        if ((null !== $inputQuota && $inputQuota < 0) || (null !== $outputQuota && $outputQuota < 0)) {
            $io->error('Quotas must be zero or positive.');

            return Command::FAILURE;
        }
        if (null === $newEmail && null === $first && null === $last && !$block && !$unblock && null === $inputQuota && null === $outputQuota && !$disableTotp) {
            $io->error('Nothing to change: pass at least one option.');

            return Command::FAILURE;
        }

        if (null !== $newEmail) {
            $newEmail = trim($newEmail);
            if (false === filter_var($newEmail, \FILTER_VALIDATE_EMAIL)) {
                $io->error(\sprintf('"%s" is not a valid email address.', $newEmail));

                return Command::FAILURE;
            }
            $holder = $this->users->findOneByEmail($newEmail);
            if (null !== $holder && $holder->getId() !== $user->getId()) {
                $io->error(\sprintf('A user with the email "%s" already exists.', $newEmail));

                return Command::FAILURE;
            }
            $user->setEmail($newEmail);
        }

        if (null !== $first) {
            $user->setFirstName('' === trim($first) ? null : trim($first));
        }
        if (null !== $last) {
            $user->setLastName('' === trim($last) ? null : trim($last));
        }
        if (null !== $inputQuota) {
            $user->setInputTokenQuota($inputQuota);
        }
        if (null !== $outputQuota) {
            $user->setOutputTokenQuota($outputQuota);
        }
        if ($block || $unblock) {
            $user->setIsBlocked($block);
        }

        if ($disableTotp) {
            $this->totp->disable($user);
        }

        $this->em->flush();
        // an open browser is not asked for its credentials again: blocking has to close it
        if ($block) {
            $this->sessions->closeEvery($user);
        }
        $io->success(\sprintf('User updated: %s', $user->getEmail()));

        return Command::SUCCESS;
    }
}
