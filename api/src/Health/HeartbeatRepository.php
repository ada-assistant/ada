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

namespace App\Health;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Raw DBAL, one statement per call: it runs inside the loop of a worker, where the ORM would keep entities
 * alive and a failed INSERT would abort a PostgreSQL transaction.
 */
class HeartbeatRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function beat(string $name, \DateTimeImmutable $now): void
    {
        $this->upsert($name, $now, 'beat_at = excluded.beat_at', null, false);
    }

    public function markBusy(string $name, \DateTimeImmutable $now): void
    {
        $this->upsert($name, $now, 'beat_at = excluded.beat_at, busy_since = excluded.busy_since', $now, false);
    }

    public function markFree(string $name, \DateTimeImmutable $now): void
    {
        $this->upsert($name, $now, 'beat_at = excluded.beat_at, busy_since = NULL', null, false);
    }

    /** a recurring job ran: failed_at keeps the date of its last failure until the next one */
    public function markJob(string $name, \DateTimeImmutable $now, bool $failed): void
    {
        $this->upsert($name, $now, 'beat_at = excluded.beat_at'.($failed ? ', failed_at = excluded.failed_at' : ''), null, $failed);
    }

    public function delete(string $name): void
    {
        $this->connection->executeStatement('DELETE FROM heartbeat WHERE name = ?', [$name]);
    }

    /** @return list<HeartbeatRow> */
    public function all(): array
    {
        $rows = [];
        foreach ($this->connection->fetchAllAssociative('SELECT name, beat_at, busy_since, failed_at FROM heartbeat ORDER BY name') as $row) {
            $rows[] = new HeartbeatRow(
                (string) $row['name'],
                $this->date($row['beat_at']) ?? new \DateTimeImmutable(),
                $this->date($row['busy_since']),
                $this->date($row['failed_at']),
            );
        }

        return $rows;
    }

    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM heartbeat WHERE beat_at < :threshold',
            ['threshold' => $threshold],
            ['threshold' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function upsert(string $name, \DateTimeImmutable $now, string $set, ?\DateTimeImmutable $busySince, bool $failed): void
    {
        $this->connection->executeStatement(
            'INSERT INTO heartbeat (name, beat_at, busy_since, failed_at) VALUES (:name, :now, :busy, :failed) ON CONFLICT (name) DO UPDATE SET '.$set,
            ['name' => $name, 'now' => $now, 'busy' => $busySince, 'failed' => $failed ? $now : null],
            ['now' => Types::DATETIME_IMMUTABLE, 'busy' => Types::DATETIME_IMMUTABLE, 'failed' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        return null === $value ? null : $this->connection->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);
    }
}
