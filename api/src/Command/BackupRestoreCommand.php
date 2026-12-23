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

use App\Backup\BackupException;
use App\Backup\BackupRestorer;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:backup:restore',
    description: 'Restore an archive into this instance: the database and the files of the media directory',
)]
final readonly class BackupRestoreCommand
{
    public function __construct(private BackupRestorer $restorer)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument(description: 'The archive: a path, or a name in the backup directory')]
        string $archive,
        #[Option(description: 'Replace an instance that already holds data')]
        bool $force = false,
        #[Option(description: 'Accept an archive in clear although ADA_BACKUP_PASSPHRASE is set')]
        bool $allowUnencrypted = false,
    ): int {
        if ($force && $input->isInteractive() && !$io->confirm('Every account, conversation and file of this instance is replaced by the archive. Continue?', false)) {
            $io->note('Nothing was restored.');

            return Command::SUCCESS;
        }

        try {
            $report = $this->restorer->restore($archive, $force, $allowUnencrypted);
        } catch (BackupException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Restored: %d account(s), %d conversation(s), %d file(s) of media. Everyone signs in again: sessions are not part of a backup.', $report->users, $report->conversations, $report->backup->files));
        if ([] !== $report->backup->missing) {
            $io->warning(\sprintf('%d file(s) of media listed in the manifest were not in the archive and stay missing.', \count($report->backup->missing)));
        }
        $io->note('A scheduled task whose time passed while Ada was down runs once at the next start.');
        $io->note('What changed since the backup is undone too: a terminal unlinked, a password changed or an account blocked since then are as they were.');

        return Command::SUCCESS;
    }
}
