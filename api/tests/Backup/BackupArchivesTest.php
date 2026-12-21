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

use App\Backup\BackupArchives;

final class BackupArchivesTest extends BackupTestCase
{
    public function testTheNameCarriesTheDateInUtcTheVersionAndTheEncryption(): void
    {
        $at = new \DateTimeImmutable('2026-12-21 03:04:05', new \DateTimeZone('Europe/Paris'));

        self::assertSame('ada-backup-20261221-020405Z-0.5.1.tar', BackupArchives::fileName($at, '0.5.1', false));
        self::assertSame('ada-backup-20261221-020405Z-0.5.1.tar.enc', BackupArchives::fileName($at, '0.5.1', true));
        self::assertSame('ada-backup-20261221-020405Z-dev.tar', BackupArchives::fileName($at, 'not a/version', false), 'a version that is no file name becomes "dev"');
    }

    private function archives(): BackupArchives
    {
        foreach (['ada-backup-20261219-020000Z-0.5.0.tar', 'ada-backup-20261220-020000Z-0.5.1.tar.enc', 'ada-backup-20261221-020000Z-0.5.1.tar', 'ada-backup-20261222-020000Z-0.5.1.tar.partial', 'notes.txt', 'ada-backup-latest.tar', 'database.sql'] as $name) {
            file_put_contents($this->tmp().'/'.$name, 'x');
        }
        symlink('/etc/hostname', $this->tmp().'/ada-backup-20261223-020000Z-0.5.1.tar');

        return new BackupArchives($this->tmp());
    }

    public function testOnlyTheArchivesOfAdaAreListedNewestFirst(): void
    {
        $all = $this->archives()->all();

        self::assertSame(['ada-backup-20261221-020000Z-0.5.1.tar', 'ada-backup-20261220-020000Z-0.5.1.tar.enc', 'ada-backup-20261219-020000Z-0.5.0.tar'], array_map(static fn ($a): string => $a->name, $all));
        self::assertTrue($all[1]->encrypted);
        self::assertSame('0.5.0', $all[2]->version);
        self::assertSame('2026-12-21 02:00', $all[0]->createdAt->format('Y-m-d H:i'));
    }

    public function testPruningKeepsTheNewestAndNothingElseIsTouched(): void
    {
        $archives = $this->archives();

        self::assertSame(2, $archives->prune(1));

        self::assertSame(['ada-backup-20261221-020000Z-0.5.1.tar'], array_map(static fn ($a): string => $a->name, $archives->all()));
        foreach (['notes.txt', 'ada-backup-latest.tar', 'database.sql', 'ada-backup-20261222-020000Z-0.5.1.tar.partial'] as $kept) {
            self::assertFileExists($this->tmp().'/'.$kept);
        }
        self::assertTrue(is_link($this->tmp().'/ada-backup-20261223-020000Z-0.5.1.tar'), 'a link is not an archive: not deleted either');
    }

    public function testPruningNeverKeepsLessThanOne(): void
    {
        $archives = $this->archives();

        $archives->prune(0);

        self::assertCount(1, $archives->all());
    }

    public function testAMissingDirectoryHoldsNothing(): void
    {
        self::assertSame([], (new BackupArchives($this->tmp().'/missing'))->all());
    }
}
