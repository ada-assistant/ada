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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'ada:secrets:status',
    description: 'Show which encryption key the stored secrets are written with; exits with an error on a warning',
)]
final readonly class SecretsStatusCommand
{
    public function __construct(
        private EncryptedColumns $columns,
        private SecretCipher $cipher,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        /** @var array<array-key, int> $perKey */
        $perKey = [];

        foreach ($this->columns->all() as $column) {
            foreach ($this->columns->values($column) as $value) {
                $key = $this->cipher->keyIdOf($value) ?? 'legacy';
                $perKey[$key] = ($perKey[$key] ?? 0) + 1;
            }
        }

        $io->definitionList(['Current key' => $this->cipher->currentKeyId()], ['Previous keys' => implode(', ', $this->cipher->previousKeyIds()) ?: 'none']);

        $table = [];
        foreach ($perKey as $key => $count) {
            $table[] = [$key.((string) $key === $this->cipher->currentKeyId() ? ' (current)' : ''), $count];
        }
        $io->table(['Key', 'Values'], $table);

        $warnings = [];

        if ($this->cipher->usesAppSecretFallback()) {
            $warnings[] = 'The key derives from APP_SECRET. Set ADA_ENCRYPTION_KEY, and the old APP_SECRET in ADA_ENCRYPTION_KEY_PREVIOUS, then run ada:secrets:rotate.';
        }

        foreach ($this->cipher->previousKeyIds() as $id) {
            if (!isset($perKey[$id]) && !isset($perKey['legacy'])) {
                $warnings[] = \sprintf('Previous key %s no longer encrypts anything: remove it from ADA_ENCRYPTION_KEY_PREVIOUS once the queue holds no job written with it (20 minutes after the rotation, and no RunScheduledTask in the failed transport).', $id);
            }
        }

        if ([] !== $warnings) {
            $io->warning($warnings);

            return Command::FAILURE;
        }

        $io->success('The stored secrets are written with the current key.');

        return Command::SUCCESS;
    }
}
