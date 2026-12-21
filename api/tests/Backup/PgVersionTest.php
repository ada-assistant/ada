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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PgVersionTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function outputs(): iterable
    {
        yield 'alpine' => ["pg_dump (PostgreSQL) 18.7\n", 18];
        yield 'debian and ubuntu add their build' => ["pg_dump (PostgreSQL) 18.1 (Ubuntu 18.1-1.pgdg24.04+2)\n", 18];
        yield 'an older client' => ["pg_dump (PostgreSQL) 16.4 (Debian 16.4-1.pgdg120+1)\n", 16];
        yield 'a beta' => ["pg_dump (PostgreSQL) 19beta1\n", 19];
        yield 'nothing' => ['', 0];
    }

    #[DataProvider('outputs')]
    public function testTheMajorVersionOfTheClientIsRead(string $output, int $major): void
    {
        self::assertSame($major, BackupDatabase::majorOf($output));
    }
}
