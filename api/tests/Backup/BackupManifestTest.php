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

use App\Backup\BackupException;
use App\Backup\BackupManifest;
use PHPUnit\Framework\TestCase;

final class BackupManifestTest extends TestCase
{
    private function manifest(): BackupManifest
    {
        return new BackupManifest('2026-12-21T02:00:00+00:00', '0.5.1', 'DoctrineMigrations\\Version20261220171343', '180007', 1234, str_repeat('a', 64), [['path' => 'uploads/ab/x.png', 'size' => 10, 'sha256' => str_repeat('b', 64)]], ['sessions'], 'ciphertext');
    }

    public function testItRoundTrips(): void
    {
        self::assertEquals($this->manifest(), BackupManifest::fromJson($this->manifest()->toJson()));
    }

    public function testTheDigestCoversEverythingButTheKeyCheck(): void
    {
        $manifest = $this->manifest();

        self::assertSame($manifest->digest(), $manifest->withKeyCheck('another')->digest());
        self::assertSame($manifest->digest(), BackupManifest::fromJson($manifest->toJson())->digest());
        self::assertNotSame($manifest->digest(), new BackupManifest('2026-12-21T02:00:00+00:00', '0.5.1', 'DoctrineMigrations\\Version20261220171343', '180007', 1234, str_repeat('c', 64), [], ['sessions'], 'ciphertext')->digest());
    }

    /** @return iterable<string, array{string}> */
    public static function broken(): iterable
    {
        yield 'not json' => ['{'];
        yield 'not an object' => ['"manifest"'];
        yield 'a format of the future' => ['{"format": 3}'];
        yield 'the format before the manifest was signed' => ['{"format": 1}'];
        yield 'missing parts' => ['{"format": 2}'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('broken')]
    public function testAnInvalidManifestIsRefused(string $json): void
    {
        $this->expectException(BackupException::class);

        BackupManifest::fromJson($json);
    }

    public function testAMediaPathThatClimbsOutIsRefused(): void
    {
        $data = json_decode($this->manifest()->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        $data['media'][0]['path'] = '../../etc/passwd';

        $this->expectException(BackupException::class);

        BackupManifest::fromJson(json_encode($data, \JSON_THROW_ON_ERROR));
    }
}
