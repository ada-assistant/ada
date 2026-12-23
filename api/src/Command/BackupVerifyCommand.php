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
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:backup:verify',
    description: 'Check an archive: its format, its digests, its encryption key and its version; nothing is written to the instance',
)]
final readonly class BackupVerifyCommand
{
    public function __construct(private BackupRestorer $restorer)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The archive: a path, or a name in the backup directory')]
        string $archive,
        #[Option(description: 'Accept an archive in clear although ADA_BACKUP_PASSPHRASE is set')]
        bool $allowUnencrypted = false,
    ): int {
        try {
            $backup = $this->restorer->verify($archive, $allowUnencrypted);
        } catch (BackupException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Valid: Ada %s, created %s, %d file(s) of media.', $backup->manifest->adaVersion, $backup->manifest->createdAt, $backup->files));
        if ([] !== $backup->missing) {
            $io->warning(\sprintf('%d file(s) of media listed in the manifest are not in the archive (deleted while it was made); they stay missing after a restoration.', \count($backup->missing)));
        }

        return Command::SUCCESS;
    }
}
