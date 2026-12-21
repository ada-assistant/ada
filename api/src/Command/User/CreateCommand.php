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

use App\Entity\User;
use App\Mailer\Mailer;
use App\User\UserAdministration;
use App\User\UserAdministrationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

#[AsCommand(name: 'ada:user:create', description: 'Create a user and mail them a link to choose their password, or none for an SSO-only account')]
final readonly class CreateCommand
{
    public function __construct(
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
        #[Option(description: 'No password: the account signs in through an SSO provider only')] bool $ssoOnly = false,
        #[Option(description: 'Make the user an administrator')] bool $admin = false,
    ): int {
        if ($ssoOnly && (null !== $password || $askPassword)) {
            $io->error('--sso-only cannot be combined with --password or --ask-password.');

            return Command::FAILURE;
        }

        if ($askPassword) {
            $password = (string) $io->askHidden('Password');
            if ('' === $password) {
                $io->error('The password cannot be empty.');

                return Command::FAILURE;
            }
        }

        $plainPassword = $ssoOnly ? null : $password ?? bin2hex(random_bytes(8));

        try {
            $user = $this->administration->create($email, $first, $last, $plainPassword, $admin);
        } catch (UserAdministrationException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $email = (string) $user->getEmail();

        if ($ssoOnly) {
            $io->success(\sprintf('User created: %s (SSO only, no password)', $email));

            return Command::SUCCESS;
        }

        $io->success(\sprintf('User created: %s', $email));

        $emailed = !$noEmail && $this->sendWelcome($io, $user);
        // a generated password nobody was told would lock the account out
        if (null === $password && !$emailed) {
            $io->note(\sprintf('Generated password: %s', $plainPassword));
        }

        return Command::SUCCESS;
    }

    // the user exists either way: a mail that cannot go out is a warning, not a failure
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
