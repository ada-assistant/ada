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

use App\Audit\AuditLogger;
use App\Backup\ArchiveCipher;
use App\Backup\BackupArchives;
use App\Backup\BackupCreator;
use App\Backup\BackupException;
use App\Backup\BackupManifest;
use App\Backup\BackupRestorer;
use App\Backup\FileSink;
use App\Enum\AuditAction;
use App\Security\SecretCipher;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BackupRestorerTest extends BackupTestCase
{
    private SecretCipher $secrets;
    private FakeDatabase $database;
    private string $sourceMedia;
    private string $targetMedia;
    private string $backups;

    protected function setUp(): void
    {
        $this->secrets = new SecretCipher('test-secret');
        $this->database = new FakeDatabase();
        $this->sourceMedia = $this->tmp().'/source-media';
        $this->targetMedia = $this->tmp().'/target-media';
        $this->backups = $this->tmp().'/backups';
        mkdir($this->sourceMedia.'/uploads/ab', 0o700, true);
        file_put_contents($this->sourceMedia.'/uploads/ab/one.png', 'PNG-ONE');
        file_put_contents($this->sourceMedia.'/two.mp3', 'MP3-TWO');
    }

    private function create(?string $passphrase = null): string
    {
        $creator = new BackupCreator(new FakeDatabase(), new BackupArchives($this->backups), new ArchiveCipher(1, 8 << 20), $this->secrets, new LockFactory(new InMemoryStore()), new MockClock('2026-12-21 02:00:00 UTC'), new NullLogger(), $this->sourceMedia, '0.5.1', $passphrase);

        return $creator->create()->archive->path;
    }

    private function restorer(?string $passphrase = null, ?SecretCipher $secrets = null, ?AuditLogger $audit = null): BackupRestorer
    {
        return new BackupRestorer($this->database, new BackupArchives($this->backups), new ArchiveCipher(1, 8 << 20), $secrets ?? $this->secrets, $this->targetMedia, $passphrase, $audit ?? $this->createStub(AuditLogger::class));
    }

    public function testARestorationIsRecordedAndAVerificationIsNot(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('record')->with(AuditAction::ADMIN_BACKUP_RESTORED);
        $archive = $this->create();

        $this->restorer(audit: $audit)->verify($archive);
        $this->restorer(audit: $audit)->restore($archive);
    }

    public function testAnArchiveIsVerifiedWithoutWritingAnything(): void
    {
        $backup = $this->restorer()->verify($this->create());

        self::assertSame(2, $backup->files);
        self::assertSame([], $backup->missing);
        self::assertSame('0.5.1', $backup->manifest->adaVersion);
        self::assertNull($this->database->restored);
        self::assertDirectoryDoesNotExist($this->targetMedia);
        self::assertSame(['ada-backup-20261221-020000Z-0.5.1.tar'], array_values(array_diff(scandir($this->backups) ?: [], ['.', '..'])), 'the extraction directory is removed');
    }

    public function testItRestoresTheDatabaseAndTheMediaOfAnEmptyInstance(): void
    {
        $report = $this->restorer()->restore($this->create());

        self::assertSame('DUMP-OF-THE-DATABASE', $this->database->restored);
        self::assertSame('PNG-ONE', file_get_contents($this->targetMedia.'/uploads/ab/one.png'));
        self::assertSame('MP3-TWO', file_get_contents($this->targetMedia.'/two.mp3'));
        self::assertSame([3, 12, 2], [$report->users, $report->conversations, $report->backup->files]);
    }

    public function testAnArchiveCanBeNamedByItsNameInTheBackupDirectory(): void
    {
        $this->create();

        self::assertSame(2, $this->restorer()->verify('ada-backup-20261221-020000Z-0.5.1.tar')->files);
    }

    public function testAnEncryptedArchiveNeedsItsPassphrase(): void
    {
        $archive = $this->create('a long passphrase');

        self::assertSame(2, $this->restorer('a long passphrase')->verify($archive)->files);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('ADA_BACKUP_PASSPHRASE');
        $this->restorer()->verify($archive);
    }

    public function testAnArchiveInClearIsNotTakenForOneOfAnInstanceThatEncryptsThem(): void
    {
        $archive = $this->create();

        try {
            $this->restorer('a long passphrase')->restore($archive);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('--allow-unencrypted', $e->getMessage());
        }
        self::assertNull($this->database->restored);

        self::assertSame(2, $this->restorer('a long passphrase')->verify($archive, allowUnencrypted: true)->files);
    }

    public function testAManifestRewrittenAroundAnotherDumpIsRefusedHoweverConsistent(): void
    {
        // whoever holds an archive in clear reads its key check and can recompute every digest
        $genuine = $this->manifest();
        $forged = $this->manifest(['database' => ['size' => \strlen('ANOTHER-DUMP'), 'sha256' => hash('sha256', 'ANOTHER-DUMP')]])->withKeyCheck($genuine->keyCheck);

        try {
            $this->restorer()->restore($this->handmade($forged, 'ANOTHER-DUMP', []));
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('changed since', $e->getMessage());
        }
        self::assertNull($this->database->restored);
    }

    public function testWhatAKilledRunLeftBehindIsRemovedOnceItIsOld(): void
    {
        mkdir($this->backups.'/.restore-old', 0o700, true);
        file_put_contents($this->backups.'/.restore-old/database.dump', 'CLEAR');
        touch($this->backups.'/.restore-old', time() - 2 * 86400);
        mkdir($this->backups.'/.restore-running', 0o700);

        $this->restorer()->verify($this->create());

        self::assertDirectoryDoesNotExist($this->backups.'/.restore-old');
        self::assertDirectoryExists($this->backups.'/.restore-running');
    }

    public function testAWrongPassphraseIsRefused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('wrong passphrase');

        $this->restorer('another passphrase')->verify($this->create('a long passphrase'));
    }

    public function testAnotherEncryptionKeyIsRefusedBeforeAnythingIsWritten(): void
    {
        $archive = $this->create();

        try {
            $this->restorer(null, new SecretCipher('another-secret'))->restore($archive);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('encryption key', $e->getMessage());
        }

        self::assertNull($this->database->restored);
        self::assertDirectoryDoesNotExist($this->targetMedia);
    }

    /** @return iterable<string, array{string, string}> */
    public static function heads(): iterable
    {
        yield 'a schema older than the code' => ['App\\Migrations\\Version2', 'older'];
        yield 'a schema newer than the code' => ['App\\Migrations\\Version0', 'newer'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('heads')]
    public function testAnArchiveOfAnotherSchemaIsRefusedWithTheVersionToRun(string $codeHead, string $word): void
    {
        $archive = $this->create();
        $this->database->head = $codeHead;

        try {
            $this->restorer()->restore($archive);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString($word, $e->getMessage());
            self::assertStringContainsString('ADA_VERSION=0.5.1', $e->getMessage());
        }

        self::assertNull($this->database->restored);
    }

    public function testAnInstanceThatHoldsDataIsNotReplacedWithoutForce(): void
    {
        $archive = $this->create();
        $this->database->empty = false;

        try {
            $this->restorer()->restore($archive);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('--force', $e->getMessage());
        }
        self::assertNull($this->database->restored);

        $this->restorer()->restore($archive, true);
        self::assertSame('DUMP-OF-THE-DATABASE', $this->database->restored);
    }

    public function testAMediaDirectoryThatHoldsFilesIsNotAnEmptyInstanceEither(): void
    {
        $archive = $this->create();
        mkdir($this->targetMedia, 0o700);
        file_put_contents($this->targetMedia.'/precious.png', 'x');

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('--force');

        $this->restorer()->restore($archive);
    }

    public function testOtherConnectionsOnTheDatabaseRefuseTheRestoration(): void
    {
        $archive = $this->create();
        $this->database->others = 4;

        try {
            $this->restorer()->restore($archive, true);
            self::fail('The restoration must be refused.');
        } catch (BackupException $e) {
            self::assertStringContainsString('4 other connection', $e->getMessage());
            self::assertStringContainsString('docker compose stop', $e->getMessage());
        }
        self::assertNull($this->database->restored);
    }

    public function testAFileThatVanishedWhileTheBackupWasMadeIsReportedNotFatal(): void
    {
        $manifest = $this->manifest(['media' => [['path' => 'gone.png', 'size' => 3, 'sha256' => hash('sha256', 'abc')]]]);
        $archive = $this->handmade($manifest, 'DUMP-OF-THE-DATABASE', []);

        $backup = $this->restorer()->verify($archive);

        self::assertSame(['gone.png'], $backup->missing);
        self::assertSame(0, $backup->files);
    }

    public function testAnArchiveCutShortIsRefused(): void
    {
        $archive = $this->create();
        file_put_contents($archive, substr((string) file_get_contents($archive), 0, 600));

        $this->expectException(BackupException::class);

        $this->restorer()->verify($archive);
    }

    public function testADumpThatDoesNotMatchItsDigestIsRefused(): void
    {
        $archive = $this->handmade($this->manifest(), 'ANOTHER-DUMP', []);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('corrupted');

        $this->restorer()->verify($archive);
    }

    public function testAMediaFileThatDoesNotMatchItsDigestIsRefused(): void
    {
        $manifest = $this->manifest(['media' => [['path' => 'a.png', 'size' => 3, 'sha256' => hash('sha256', 'abc')]]]);
        $archive = $this->handmade($manifest, 'DUMP-OF-THE-DATABASE', [['media/a.png', 'xyz']]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('a.png');

        $this->restorer()->verify($archive);
    }

    public function testAFileTheManifestDoesNotListIsRefused(): void
    {
        $archive = $this->handmade($this->manifest(), 'DUMP-OF-THE-DATABASE', [['media/extra.png', 'x']]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('does not list');

        $this->restorer()->verify($archive);
    }

    public function testAnEntryAdaDoesNotWriteIsRefused(): void
    {
        $archive = $this->handmade($this->manifest(), 'DUMP-OF-THE-DATABASE', [['.env', 'APP_SECRET=x']]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('does not write');

        $this->restorer()->verify($archive);
    }

    public function testTheSameEntryTwiceIsRefused(): void
    {
        $archive = $this->handmade($this->manifest(), 'DUMP-OF-THE-DATABASE', [['database.dump', 'DUMP-OF-THE-DATABASE']]);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('twice');

        $this->restorer()->verify($archive);
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostileEntries(): iterable
    {
        yield 'a path that climbs out' => ['media/../../../etc/cron.d/x', '0'];
        yield 'an absolute path' => ['/etc/cron.d/x', '0'];
        yield 'a symbolic link' => ['media/link', '2'];
        yield 'a hard link' => ['media/link', '1'];
        yield 'a device' => ['media/dev', '3'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileEntries')]
    public function testAHostileEntryIsRefusedAndNothingLeavesTheExtractionDirectory(string $name, string $type): void
    {
        $archive = $this->handmade($this->manifest(), 'DUMP-OF-THE-DATABASE', [[$name, 'x', $type]]);

        try {
            $this->restorer()->restore($archive, true);
            self::fail('The archive must be refused.');
        } catch (BackupException) {
        }

        self::assertNull($this->database->restored);
        self::assertFileDoesNotExist($this->tmp().'/etc');
        self::assertDirectoryDoesNotExist($this->targetMedia);
        self::assertSame([basename($archive)], array_values(array_diff(scandir($this->backups) ?: [], ['.', '..'])));
    }

    public function testARestoredFileCannotLeaveTheMediaDirectoryThroughALink(): void
    {
        $archive = $this->create();
        mkdir($this->targetMedia, 0o700);
        mkdir($this->tmp().'/outside');
        symlink($this->tmp().'/outside', $this->targetMedia.'/uploads');

        try {
            $this->restorer()->restore($archive, true);
            self::fail('The restoration must stop.');
        } catch (BackupException $e) {
            self::assertStringContainsString('link', $e->getMessage());
        }

        self::assertSame([], array_values(array_diff(scandir($this->tmp().'/outside') ?: [], ['.', '..'])));
    }

    public function testSomethingThatIsNoArchiveIsRefused(): void
    {
        file_put_contents($this->tmp().'/notes.txt', str_repeat('text ', 400));

        $this->expectException(BackupException::class);

        $this->restorer()->verify($this->tmp().'/notes.txt');
    }

    public function testAMissingArchiveIsRefused(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('No such archive');

        $this->restorer()->verify('ada-backup-nothing.tar');
    }

    /** @param array<string, mixed> $override */
    private function manifest(array $override = []): BackupManifest
    {
        $base = ['created_at' => '2026-12-21T02:00:00+00:00', 'ada_version' => '0.5.1', 'migration' => FakeDatabase::HEAD, 'postgres_version' => '180001',
            'database' => ['size' => \strlen('DUMP-OF-THE-DATABASE'), 'sha256' => hash('sha256', 'DUMP-OF-THE-DATABASE')],
            'media' => [], 'excluded_tables' => ['sessions'], 'key_check' => ''];

        return BackupCreator::seal(BackupManifest::fromJson(json_encode(['format' => BackupManifest::FORMAT, ...$override + $base], \JSON_THROW_ON_ERROR)), $this->secrets);
    }

    /**
     * An archive the way a hostile one could be put together: any entry, any name, any type, a valid header each time.
     *
     * @param list<array{0: string, 1: string, 2?: string}> $more
     */
    private function handmade(BackupManifest $manifest, string $dump, array $more): string
    {
        $tar = self::raw('manifest.json', $manifest->toJson()).self::raw('database.dump', $dump);
        foreach ($more as $entry) {
            $tar .= self::raw($entry[0], $entry[1], $entry[2] ?? '0');
        }
        $tar .= str_repeat("\0", 1024);

        @mkdir($this->backups, 0o700);
        $path = $this->backups.'/ada-backup-20261222-020000Z-0.5.1.tar';
        $sink = new FileSink($path);
        $sink->write($tar);
        $sink->close();

        return $path;
    }

    private static function raw(string $name, string $content, string $type = '0'): string
    {
        $header = str_pad($name, 100, "\0").'0000600'."\0".'0000000'."\0".'0000000'."\0".\sprintf('%011o', \strlen($content))."\0".'00000000000'."\0".'        '.$type
            .str_repeat("\0", 100)."ustar\0".'00'.str_repeat("\0", 235);
        $header = str_pad($header, 512, "\0");
        $header = substr($header, 0, 148).\sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ".substr($header, 156);

        return $header.$content.str_repeat("\0", (512 - \strlen($content) % 512) % 512);
    }
}
