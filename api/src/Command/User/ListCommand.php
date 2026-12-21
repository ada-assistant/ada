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
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ada:user:list', description: 'List users with their token usage for the current month')]
final readonly class ListCommand
{
    public function __construct(
        private UserRepository $users,
        private TokenQuotaManager $quotaManager,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($this->users->findAllOrderedByCreatedAt() as $user) {
            $usage = $this->quotaManager->getUsage($user);

            $rows[] = [
                $user->getId(),
                $user->getEmail(),
                trim($user->getFirstName().' '.$user->getLastName()),
                $user->isAdmin() ? 'admin' : 'user',
                $user->isBlocked() ? 'blocked' : ($usage->isExhausted ? 'quota exhausted' : 'active'),
                \sprintf('%s / %s (%d%%)', number_format($usage->inputUsed), number_format($usage->inputQuota), $usage->getInputPercent()),
                \sprintf('%s / %s (%d%%)', number_format($usage->outputUsed), number_format($usage->outputQuota), $usage->getOutputPercent()),
            ];
        }

        if ([] === $rows) {
            $io->writeln('No user yet. Create one with ada:user:create.');

            return Command::SUCCESS;
        }

        $io->table(['Id', 'Email', 'Name', 'Role', 'Status', 'Input tokens', 'Output tokens'], $rows);

        return Command::SUCCESS;
    }
}
