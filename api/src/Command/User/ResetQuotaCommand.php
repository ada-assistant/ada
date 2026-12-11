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

use App\Quota\TokenQuotaManager;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:user:reset-quota', description: 'Reset a user\'s token usage for the current month')]
final readonly class ResetQuotaCommand
{
    public function __construct(
        private UserRepository $users,
        private TokenQuotaManager $quotaManager,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address of the user')] string $email,
    ): int {
        $user = $this->users->findOneByEmail(trim($email));
        if (null === $user) {
            $io->error(\sprintf('No user with the email "%s".', $email));

            return Command::FAILURE;
        }

        $this->quotaManager->resetUsage($user);
        $io->success(\sprintf('Token usage reset for %s.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
