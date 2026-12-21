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

use App\Backup\BackupArchives;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:backup:list',
    description: 'List the archives of the backup directory, the newest first',
)]
final readonly class BackupListCommand
{
    public function __construct(private BackupArchives $archives)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $all = $this->archives->all();
        if ([] === $all) {
            $io->info('No archive in the backup directory.');

            return Command::SUCCESS;
        }

        $io->table(['Archive', 'Created (UTC)', 'Ada', 'Size', 'Encrypted'], array_map(static fn ($a): array => [
            $a->name, $a->createdAt->format('Y-m-d H:i'), $a->version, Helper::formatMemory($a->size), $a->encrypted ? 'yes' : 'no',
        ], $all));

        return Command::SUCCESS;
    }
}
