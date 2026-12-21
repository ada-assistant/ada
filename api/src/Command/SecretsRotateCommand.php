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

use App\Security\EncryptedColumns;
use App\Security\SecretCipher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:secrets:rotate',
    description: 'Re-encrypt every stored secret with the current encryption key',
)]
final readonly class SecretsRotateCommand
{
    public function __construct(
        private EncryptedColumns $columns,
        private SecretCipher $cipher,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Count what would be re-encrypted, write nothing')]
        bool $dryRun = false,
        #[Option(description: 'Rows read per query')]
        int $batch = 500,
    ): int {
        $rows = [];
        $unreadable = [];
        $skipped = 0;

        foreach ($this->columns->all() as $column) {
            $label = $column['table'].'.'.$column['column'];
            $count = 0;

            foreach ($this->columns->values($column, $batch) as $id => $value) {
                if (!$this->cipher->needsRotation($value)) {
                    continue;
                }

                try {
                    $new = $this->cipher->encrypt($this->cipher->decrypt($value));
                } catch (\UnexpectedValueException) {
                    $unreadable[] = \sprintf('%s #%d', $label, $id);

                    continue;
                }

                if ($dryRun) {
                    ++$count;
                } elseif ($this->columns->replace($column, $id, $value, $new)) {
                    ++$count;
                } else {
                    ++$skipped;
                }
            }

            if ($count > 0) {
                $rows[] = [$label, $count];
            }
        }

        $io->table(['Column', $dryRun ? 'To re-encrypt' : 'Re-encrypted'], $rows);

        if ($skipped > 0) {
            $io->note(\sprintf('%d value(s) changed while the command ran and were left alone: run it again.', $skipped));
        }

        if ([] !== $unreadable) {
            $io->error(array_merge(['No key of the ring reads these values (nothing was erased):'], $unreadable));

            return Command::FAILURE;
        }

        $io->success($dryRun ? 'Dry run: nothing was written.' : \sprintf('Done with key %s.', $this->cipher->currentKeyId()));

        return Command::SUCCESS;
    }
}
