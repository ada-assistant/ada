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

use App\Backup\BackupCreator;
use App\Backup\BackupException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:backup:create',
    description: 'Create an archive of the database and the files, in the backup directory',
)]
final readonly class BackupCreateCommand
{
    public function __construct(private BackupCreator $creator)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Delete the oldest archives once this one is done, keeping this many (default: delete none)')]
        ?int $keep = null,
    ): int {
        if (null !== $keep && $keep < 1) {
            $io->error('--keep must be 1 or more.');

            return Command::FAILURE;
        }

        try {
            $result = $this->creator->create($keep);
        } catch (BackupException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if (null === $result) {
            $io->warning('Another backup is running: nothing was started.');

            return Command::SUCCESS;
        }

        $io->success(\sprintf('%s (%s, %d file(s) of media, %.1f s%s)', $result->archive->name, Helper::formatMemory($result->archive->size), $result->files, $result->seconds, $result->pruned > 0 ? ', '.$result->pruned.' old archive(s) deleted' : ''));

        if (!$result->archive->encrypted) {
            $io->note('The archive is not encrypted: set ADA_BACKUP_PASSPHRASE before it leaves this host. It holds every conversation and file. Neither the encryption key of the secrets nor .env is in it: keep them apart. The configuration of the instance is in it, encrypted with that key.');
        }

        return Command::SUCCESS;
    }
}
