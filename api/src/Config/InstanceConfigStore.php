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

namespace App\Config;

use App\Entity\InstanceConfig;
use App\Entity\User;
use App\Security\SecretCipher;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\WorkerRestarter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The configuration of the instance (providers, models, tiers, SSO, messaging apps, limits), kept
 * encrypted in the database and edited from the administration. Read once per request or per
 * worker message, by raw DBAL: nothing of it ever reaches var/cache.
 *
 * A web request is its own process, so a save applies to the next one. A worker keeps the values
 * its services were built with (`%env(ADA_*)%`, endpoints): every save asks the workers to stop
 * after their current message, and their supervisor starts them again.
 */
class InstanceConfigStore implements ResetInterface
{
    private ?AdaConfig $config = null;
    private int $revision = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly SecretCipher $cipher,
        private readonly WorkerRestarter $restartWorkers,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function current(): AdaConfig
    {
        return $this->config ??= $this->load();
    }

    // 0 until the configuration was saved once
    public function revision(): int
    {
        $this->current();

        return $this->revision;
    }

    /**
     * Replaces the whole document, provided it is valid and nobody saved since $expectedRevision was read.
     *
     * @param array<string, mixed> $document
     *
     * @throws InvalidConfigException
     * @throws ConfigConflictException
     */
    public function save(#[\SensitiveParameter] array $document, int $expectedRevision, ?User $by = null): void
    {
        AdaConfig::fromArray($document)->validate();

        $values = [
            'document' => $this->cipher->encrypt(json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)),
            'revision' => $expectedRevision + 1,
            'updated_at' => new \DateTimeImmutable(),
            'updated_by_id' => $by?->getId(),
        ];
        $types = ['updated_at' => Types::DATETIME_IMMUTABLE, 'revision' => ParameterType::INTEGER];

        // the revision in the WHERE is the whole concurrency control: one of two administrators saving at once loses
        $written = $this->connection->update('instance_config', $values, ['id' => InstanceConfig::ID, 'revision' => $expectedRevision], $types);
        if (0 === $written && 0 === $expectedRevision) {
            // the very first save. ON CONFLICT and not a caught violation: on PostgreSQL a failed statement
            // would abort whatever transaction the caller is in
            $written = $this->connection->executeStatement(
                'INSERT INTO instance_config (id, document, revision, updated_at, updated_by_id) VALUES (:id, :document, :revision, :updated_at, :updated_by_id) ON CONFLICT (id) DO NOTHING',
                ['id' => InstanceConfig::ID] + $values,
                $types,
            );
        }
        if (0 === $written) {
            throw new ConfigConflictException('The configuration was changed by someone else in the meantime.');
        }

        $this->reset();
        $this->logger->info('The instance configuration was saved.', ['revision' => $values['revision'], 'actor_id' => $by?->getId()]);

        try {
            ($this->restartWorkers)();
        } catch (\Throwable $e) {
            // saved all the same: the workers pick it up at their next restart (an hour at most)
            $this->logger->warning('The workers could not be told to restart after a configuration change.', ['exception' => $e]);
        }
    }

    public function reset(): void
    {
        $this->config = null;
        $this->revision = 0;
    }

    /**
     * What an instance that was never configured runs on.
     *
     * @return array<string, mixed>
     */
    protected function initialDocument(): array
    {
        return [];
    }

    /**
     * @return array{document: string, revision: int|string}|false false while nothing was saved
     */
    protected function readRow(): array|false
    {
        try {
            /* @var array{document: string, revision: int|string}|false */
            return $this->connection->fetchAssociative('SELECT document, revision FROM instance_config WHERE id = ?', [InstanceConfig::ID]);
        } catch (TableNotFoundException) {
            // before the first migration (the entrypoint clears the cache first): nothing is configured yet
            return false;
        }
    }

    private function load(): AdaConfig
    {
        $row = $this->readRow();
        if (false === $row) {
            $this->revision = 0;

            return AdaConfig::fromArray($this->initialDocument());
        }

        $this->revision = (int) $row['revision'];

        return AdaConfig::fromJson($this->cipher->decrypt($row['document']));
    }
}
