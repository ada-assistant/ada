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

namespace App\Tests\Health;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\ExecutionResult;

/**
 * The test database is built from the mapping: neither the migrations table nor the queue table exist in it, and
 * the health checks look for both.
 */
trait HealthFixtures
{
    private function applyEveryMigration(): void
    {
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        \assert($factory instanceof DependencyFactory);
        $storage = $factory->getMetadataStorage();
        $storage->ensureInitialized();

        foreach ($factory->getMigrationPlanCalculator()->getMigrations()->getItems() as $migration) {
            $storage->complete(new ExecutionResult($migration->getVersion()));
        }
    }

    private function createQueueTable(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('CREATE TABLE IF NOT EXISTS messenger_messages (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, body CLOB NOT NULL, headers CLOB NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL)');
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM messenger_messages');
    }

    private function forgetHealth(): void
    {
        self::getContainer()->get('cache.app')->clear();
    }
}
