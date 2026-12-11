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

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractSQLiteDriver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * Runs SQLite PRAGMAs (WAL, busy_timeout, synchronous=NORMAL) on every connection to avoid
 * "database is locked" under the concurrent HTTP ↔ Messenger worker workload. The
 * AbstractSQLiteDriver guard skips non-SQLite connections (DATABASE_URL is swappable).
 */
final class SqlitePragmasMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractSQLiteDriver) {
            return $driver;
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec('PRAGMA journal_mode=WAL');
                $connection->exec('PRAGMA busy_timeout=5000');
                $connection->exec('PRAGMA synchronous=NORMAL');

                return $connection;
            }
        };
    }
}
