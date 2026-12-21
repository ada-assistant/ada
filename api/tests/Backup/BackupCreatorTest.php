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

use App\Backup\ArchiveCipher;
use App\Backup\BackupArchives;
use App\Backup\BackupCreator;
use App\Backup\BackupDatabase;
use App\Backup\BackupException;
use App\Backup\BackupManifest;
use App\Backup\FileSource;
use App\Backup\TarReader;
use App\Security\SecretCipher;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BackupCreatorTest extends BackupTestCase
{
    private InMemoryStore $store;
    private SecretCipher $secrets;
    private string $media;
    private string $backups;

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
        $this->secrets = new SecretCipher('test-secret');
        $this->media = $this->tmp().'/media';
        $this->backups = $this->tmp().'/backups';
        mkdir($this->media.'/uploads/ab', 0o700, true);
        file_put_contents($this->media.'/uploads/ab/one.png', 'PNG-ONE');
        file_put_contents($this->media.'/two.mp3', 'MP3-TWO');
        symlink('/etc/hostname', $this->media.'/link-to-elsewhere');
    }

    private function creator(?string $passphrase = null, ?BackupDatabase $database = null): BackupCreator
    {
        return new BackupCreator(
            $database ?? new FakeDatabase(),
            new BackupArchives($this->backups),
            new ArchiveCipher(1, 8 << 20),
            $this->secrets,
            new LockFactory($this->store),
            new MockClock('2026-12-21 02:00:00 UTC'),
            new NullLogger(),
            $this->media,
            '0.5.1',
            $passphrase,
        );
    }

    /** @return array<string, string> name => content, in the order of the archive */
    private function read(string $path, ?string $passphrase = null): array
    {
        $cipher = new ArchiveCipher(1, 8 << 20);
        $source = new FileSource($path);
        $reader = new TarReader(null === $passphrase ? $source : $cipher->decrypting($source, $passphrase));
        $entries = [];
        while (null !== ($entry = $reader->next())) {
            $content = '';
            $reader->content(static function (string $chunk) use (&$content): void {
                $content .= $chunk;
            });
            $entries[$entry->name] = $content;
        }

        return $entries;
    }

    public function testItArchivesTheManifestTheDumpAndTheFilesOfTheMedia(): void
    {
        $result = $this->creator()->create();

        self::assertNotNull($result);
        self::assertSame('ada-backup-20261221-020000Z-0.5.1.tar', $result->archive->name);
        self::assertSame(2, $result->files);

        $entries = $this->read($result->archive->path);
        self::assertSame(['manifest.json', 'database.dump', 'media/two.mp3', 'media/uploads/ab/one.png'], array_keys($entries));
        self::assertSame('DUMP-OF-THE-DATABASE', $entries['database.dump']);
        self::assertSame('PNG-ONE', $entries['media/uploads/ab/one.png']);

        $manifest = BackupManifest::fromJson($entries['manifest.json']);
        self::assertSame('0.5.1', $manifest->adaVersion);
        self::assertSame('App\\Migrations\\Version1', $manifest->migration);
        self::assertSame(hash('sha256', 'DUMP-OF-THE-DATABASE'), $manifest->databaseSha256);
        self::assertSame(hash('sha256', 'MP3-TWO'), $manifest->media[0]['sha256']);
        self::assertContains('sessions', $manifest->excluded);
        self::assertSame(BackupCreator::KEY_CHECK, $this->secrets->decrypt($manifest->keyCheck));
        self::assertSame(['sessions', 'rememberme_token'], \array_slice(FakeDatabase::$excluded, 0, 2), 'the tables in flight are dumped without their data');
    }

    public function testALinkOfTheMediaDirectoryIsNeverFollowed(): void
    {
        $entries = $this->read($this->creator()->create()->archive->path);

        self::assertNotContains('media/link-to-elsewhere', array_keys($entries));
    }

    public function testTheArchiveIsPrivateAndNothingIsLeftBehind(): void
    {
        $this->creator()->create();

        self::assertSame(0o700, fileperms($this->backups) & 0o777);
        $files = array_values(array_diff(scandir($this->backups) ?: [], ['.', '..']));
        self::assertCount(1, $files, 'no .partial, no work directory');
        self::assertSame(0o600, fileperms($this->backups.'/'.$files[0]) & 0o777);
    }

    public function testWithAPassphraseTheArchiveIsEncryptedAndReadsBack(): void
    {
        $result = $this->creator('a long passphrase')->create();

        self::assertTrue($result->archive->encrypted);
        self::assertStringEndsWith('.tar.enc', $result->archive->name);
        self::assertStringNotContainsString('PNG-ONE', (string) file_get_contents($result->archive->path));
        self::assertSame('PNG-ONE', $this->read($result->archive->path, 'a long passphrase')['media/uploads/ab/one.png']);
    }

    public function testRetentionRunsAfterTheArchiveIsComplete(): void
    {
        mkdir($this->backups, 0o700);
        foreach (['20261218', '20261219', '20261220'] as $day) {
            file_put_contents($this->backups.'/ada-backup-'.$day.'-020000Z-0.5.1.tar', 'old');
        }

        $result = $this->creator()->create(2);

        self::assertSame(2, $result->pruned);
        self::assertSame(['ada-backup-20261221-020000Z-0.5.1.tar', 'ada-backup-20261220-020000Z-0.5.1.tar'], array_map(static fn ($a): string => $a->name, (new BackupArchives($this->backups))->all()));
    }

    public function testAFailedBackupDeletesNothingAndLeavesNothing(): void
    {
        mkdir($this->backups, 0o700);
        file_put_contents($this->backups.'/ada-backup-20261220-020000Z-0.5.1.tar', 'precious');
        $failing = new FakeDatabase();
        $failing->failDump = true;

        try {
            $this->creator(null, $failing)->create(1);
            self::fail('The backup must fail.');
        } catch (BackupException) {
        }

        self::assertSame(['ada-backup-20261220-020000Z-0.5.1.tar'], array_values(array_diff(scandir($this->backups) ?: [], ['.', '..'])), 'the previous archive is kept, nothing else is left');
    }

    public function testAFailedDumpDoesNotLeaveAnArchive(): void
    {
        $database = new FakeDatabase();
        $database->failDump = true;

        $this->expectException(BackupException::class);
        try {
            $this->creator(null, $database)->create();
        } finally {
            self::assertSame([], array_values(array_diff(scandir($this->backups) ?: [], ['.', '..'])));
        }
    }

    public function testASecondBackupWhileOneRunsDoesNotStart(): void
    {
        $lock = (new LockFactory($this->store))->createLock('backup', 3600);
        self::assertTrue($lock->acquire());

        self::assertNull($this->creator()->create());

        $lock->release();
        self::assertNotNull($this->creator()->create());
    }
}

/** answers for the database: the real one needs PostgreSQL and its client tools */
final class FakeDatabase extends BackupDatabase
{
    /** @var list<string> */
    public static array $excluded = [];
    public bool $failDump = false;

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

    public function serverVersionNumber(): int
    {
        return 180001;
    }

    public function migrationHead(): string
    {
        return 'App\\Migrations\\Version1';
    }
}
