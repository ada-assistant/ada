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

namespace App\Tests\Backup;

use App\Backup\BackupDatabase;
use App\Backup\BackupException;

/** answers for the database: the real one needs PostgreSQL and its client tools */
final class FakeDatabase extends BackupDatabase
{
    public const string HEAD = 'App\\Migrations\\Version1';

    /** @var list<string> */
    public static array $excluded = [];
    public bool $failDump = false;
    public bool $empty = true;
    public int $others = 0;
    public string $head = self::HEAD;
    public ?string $restored = null;

    public function __construct()
    {
    }

    public function assertReady(): void
    {
    }

    public function dump(string $file, string ...$excludedTables): void
    {
        self::$excluded = $excludedTables;
        if ($this->failDump) {
            throw new BackupException('pg_dump failed');
        }
        file_put_contents($file, 'DUMP-OF-THE-DATABASE');
    }

    public function restore(string $file): void
    {
        $this->restored = (string) file_get_contents($file);
    }

    public function serverVersionNumber(): int
    {
        return 180001;
    }

    public function migrationHead(): string
    {
        return self::HEAD;
    }

    public function codeMigrationHead(): string
    {
        return $this->head;
    }

    public function isEmpty(): bool
    {
        return $this->empty;
    }

    public function otherConnections(): int
    {
        return $this->others;
    }

    public function count(string $table): int
    {
        return 'user' === $table ? 3 : 12;
    }
}
