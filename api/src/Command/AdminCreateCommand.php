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

use App\Entity\User;
use App\Mailer\Mailer;
use App\Repository\UserRepository;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * The one account the console deals with: the administrator who then manages every other account,
 * and the instance, from the web interface. Also the way back in when no administrator can sign in.
 */
#[AsCommand(name: 'ada:admin:create', description: 'Create an administrator, or make an existing account one')]
final readonly class AdminCreateCommand
{
    public function __construct(
        private UserRepository $users,
        private UserAdministration $administration,
        private ResetPasswordHelperInterface $resetPasswordHelper,
        private Mailer $mailer,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address')] string $email,
        #[Option(description: 'First name')] ?string $first = null,
        #[Option(description: 'Last name')] ?string $last = null,
        #[Option(description: 'Password (generated if absent); it stays in the shell history, prefer --ask-password')] ?string $password = null,
        #[Option(description: 'Ask for the password without echoing it')] bool $askPassword = false,
        #[Option(description: 'Do not send the welcome email')] bool $noEmail = false,
    ): int {
        $existing = $this->users->findOneByEmail(trim($email));
        if (null !== $existing) {
            return $this->promote($io, $existing);
        }

        if ($askPassword) {
            $password = (string) $io->askHidden('Password');
            if ('' === $password) {
                $io->error('The password cannot be empty.');

                return Command::FAILURE;
            }
        }

        $plainPassword = $password ?? bin2hex(random_bytes(8));

        try {
            $user = $this->administration->create($email, $first, $last, $plainPassword, admin: true);
        } catch (UserAdministrationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Administrator created: %s', $user->getEmail()));

        $emailed = !$noEmail && $this->sendWelcome($io, $user);
        // a generated password nobody was told would lock the account out
        if (null === $password && !$emailed) {
            $io->note(\sprintf('Generated password: %s', $plainPassword));
        }

        return Command::SUCCESS;
    }

    // the account keeps its name and its password: only the role changes, and its sessions are closed
    private function promote(SymfonyStyle $io, User $user): int
    {
        if ($user->isAdmin()) {
            $io->writeln(\sprintf('%s is already an administrator.', $user->getEmail()));

            return Command::SUCCESS;
        }

        $this->administration->setAdmin($user, true);
        $io->success(\sprintf('%s is now an administrator.', $user->getEmail()));
        if ($user->isBlocked()) {
            $io->warning('This account is blocked: it cannot sign in until an administrator unblocks it.');
        }

        return Command::SUCCESS;
    }

    // the account exists either way: a mail that cannot go out is a warning, not a failure
    private function sendWelcome(SymfonyStyle $io, User $user): bool
    {
        try {
            $this->mailer->sendWelcome($user, $this->resetPasswordHelper->generateResetToken($user));
        } catch (\Throwable $e) {
            $io->warning(\sprintf('The welcome email could not be sent: %s', $e->getMessage()));

            return false;
        }

        $io->writeln(\sprintf('A welcome email was sent to %s.', $user->getEmail()));

        return true;
    }
}
