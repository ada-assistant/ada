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

namespace App\Backup;

use App\Security\SecretCipher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * One archive: a manifest, the database dump, the files of the media directory. The database is dumped first and the
 * files after: files are never rewritten, so what the dump refers to is still there when it is archived (a file that
 * vanished meanwhile is missing from the archive, and restoration says so). Nothing under its final name until it is complete.
 */
class BackupCreator
{
    public const string KEY_CHECK = 'ada-backup-key-check';

    public function __construct(
        private readonly BackupDatabase $database,
        private readonly BackupArchives $archives,
        private readonly ArchiveCipher $cipher,
        private readonly SecretCipher $secrets,
        #[Autowire(service: 'app.chat_turn_lock_factory')]
        private readonly LockFactory $locks,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        #[Autowire('%ada.media_dir%')]
        private readonly string $mediaDir,
        #[Autowire('%ada.version%')]
        private readonly ?string $version,
        #[Autowire('%env(default::ADA_BACKUP_PASSPHRASE)%')]
        private readonly ?string $passphrase,
    ) {
    }

    // the proof that this instance's key made the archive, and made it with this manifest
    public static function seal(BackupManifest $manifest, SecretCipher $secrets): BackupManifest
    {
        return $manifest->withKeyCheck($secrets->encrypt(self::KEY_CHECK.':'.$manifest->digest()));
    }

    public function isEncrypted(): bool
    {
        return '' !== (string) $this->passphrase;
    }

    /**
     * @param int|null $keep archives to keep afterwards, the newest ones (null: delete none)
     *
     * @return BackupResult|null null when another backup is running: it is not started twice
     *
     * @throws BackupException
     */
    public function create(?int $keep = null): ?BackupResult
    {
        $started = microtime(true);
        $lock = $this->locks->createLock('backup', 3600);
        if (!$lock->acquire()) {
            return null;
        }

        $dir = $this->archives->directory();
        $work = $dir.'/'.BackupArchives::WORK_PREFIX.bin2hex(random_bytes(6));
        $partial = null;

        try {
            $this->database->assertReady();
            if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
                throw new BackupException('The backup directory cannot be created.');
            }
            @chmod($dir, 0o700);
            // a run that was killed left the whole database in clear, next to archives that may be encrypted
            $this->archives->sweep(BackupArchives::WORK_PREFIX);
            $this->archives->sweep(BackupArchives::RESTORE_PREFIX, BackupArchives::STALE_AFTER);
            if (!@mkdir($work, 0o700)) {
                throw new BackupException('The backup directory is not writable.');
            }

            $dump = $work.'/'.BackupManifest::DUMP;
            $this->database->dump($dump, ...TableClassification::IN_FLIGHT);
            $lock->refresh();

            $media = $this->walkMedia($lock);
            $manifest = self::seal(new BackupManifest(
                ($now = $this->clock->now())->format(\DATE_ATOM),
                $this->version ?: 'dev',
                $this->database->migrationHead(),
                (string) $this->database->serverVersionNumber(),
                (int) filesize($dump),
                hash_file('sha256', $dump) ?: '',
                $media,
                TableClassification::IN_FLIGHT,
                '',
            ), $this->secrets);

            $name = BackupArchives::fileName(\DateTimeImmutable::createFromInterface($now), $this->version ?: 'dev', $this->isEncrypted());
            $partial = $dir.'/'.$name.'.partial';
            $files = $this->write($partial, $manifest, $dump, $lock);

            if (!@rename($partial, $dir.'/'.$name)) {
                throw new BackupException('The archive cannot be moved to its final name.');
            }
            $partial = null;

            $pruned = null === $keep ? 0 : $this->archives->prune($keep);
            $archive = array_find($this->archives->all(), static fn (BackupArchive $a): bool => $a->name === $name);
            \assert(null !== $archive);

            $result = new BackupResult($archive, $files, microtime(true) - $started, $pruned);
            $this->logger->info('A backup was created.', ['seconds' => round($result->seconds, 1), 'size' => $archive->size, 'files' => $files, 'encrypted' => $archive->encrypted, 'pruned' => $pruned]);

            return $result;
        } finally {
            if (null !== $partial) {
                @unlink($partial);
            }
            if (is_dir($work)) {
                foreach (glob($work.'/*') ?: [] as $leftover) {
                    @unlink($leftover);
                }
                @rmdir($work);
            }
            $lock->release();
        }
    }

    /** @return list<array{path: string, size: int, sha256: string}> */
    private function walkMedia(LockInterface $lock): array
    {
        if (!is_dir($this->mediaDir)) {
            return [];
        }

        $root = rtrim($this->mediaDir, '/');
        $media = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            // a link could lead anywhere: only what is really a file of the media directory is archived
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }

            $path = substr($file->getPathname(), \strlen($root) + 1);
            $hash = @hash_file('sha256', $file->getPathname());
            if (false === $hash) {
                continue;
            }
            $media[] = ['path' => ArchivePath::assertSafe($path), 'size' => (int) $file->getSize(), 'sha256' => $hash];
            $lock->refresh();
        }

        usort($media, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $media;
    }

    private function write(string $partial, BackupManifest $manifest, string $dump, LockInterface $lock): int
    {
        $sink = new FileSink($partial);
        if ($this->isEncrypted()) {
            $sink = $this->cipher->encrypting($sink, (string) $this->passphrase);
        }

        $files = 0;
        try {
            $tar = new TarWriter($sink);
            $tar->addContent(BackupManifest::FILE, $manifest->toJson());
            $tar->addFile(BackupManifest::DUMP, $dump, $manifest->databaseSize);

            foreach ($manifest->media as $file) {
                $path = rtrim($this->mediaDir, '/').'/'.$file['path'];
                if (!is_file($path)) {
                    continue;
                }
                $tar->addFile(BackupManifest::MEDIA.$file['path'], $path, $file['size']);
                ++$files;
                $lock->refresh();
            }

            $tar->finish();
        } finally {
            $sink->close();
        }

        return $files;
    }
}
