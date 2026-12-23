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

use App\Audit\AuditLogger;
use App\Enum\AuditAction;
use App\Enum\AuditOrigin;
use App\Security\SecretCipher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads an archive the way a hostile one would be read: its entries are named and ordered by Ada or refused, every
 * digest is checked, and nothing is written to the database or the media directory before everything has been checked.
 * It talks to the database in raw DBAL and tools, never through the ORM: it has to start on a database that has no schema.
 */
class BackupRestorer
{
    private const int MAX_MANIFEST = 16 << 20;

    public function __construct(
        private readonly BackupDatabase $database,
        private readonly BackupArchives $archives,
        private readonly ArchiveCipher $cipher,
        private readonly SecretCipher $secrets,
        #[Autowire('%ada.media_dir%')]
        private readonly string $mediaDir,
        #[Autowire('%env(default::ADA_BACKUP_PASSPHRASE)%')]
        private readonly ?string $passphrase,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Every check of a restoration, nothing written.
     *
     * @throws BackupException
     */
    public function verify(string $archive, bool $allowUnencrypted = false): VerifiedBackup
    {
        $work = $this->workDir();
        try {
            return $this->extract($archive, $work, $allowUnencrypted);
        } finally {
            BackupArchives::remove($work);
        }
    }

    /**
     * @throws BackupException
     */
    public function restore(string $archive, bool $force = false, bool $allowUnencrypted = false): RestoreReport
    {
        $work = $this->workDir();
        try {
            $backup = $this->extract($archive, $work, $allowUnencrypted);
            $this->database->assertReady();

            if (!$force && (!$this->database->isEmpty() || !$this->mediaIsEmpty())) {
                throw new BackupException('This instance already holds data: restoring replaces all of it. Restore on a new installation, or pass --force if that is what you want.');
            }

            if (($others = $this->database->otherConnections()) > 0) {
                throw new BackupException(\sprintf('%d other connection(s) are open on the database: stop the rest of Ada first (docker compose stop php worker-chat worker-scheduler worker-channels), then run the restoration with `docker compose run --rm --no-deps php …`.', $others));
            }

            $this->database->restore($work.'/'.BackupManifest::DUMP);
            $this->copyMedia($work, $backup);
            // into the restored database: a line written before the restoration would be replaced with it
            $this->audit->record(AuditAction::ADMIN_BACKUP_RESTORED, context: ['version' => $backup->manifest->adaVersion], origin: AuditOrigin::CONSOLE);

            return new RestoreReport($backup, $this->database->count('user'), $this->database->count('conversation'));
        } finally {
            BackupArchives::remove($work);
        }
    }

    private function workDir(): string
    {
        $dir = $this->archives->directory().'/'.BackupArchives::RESTORE_PREFIX.bin2hex(random_bytes(6));
        if (!is_dir($this->archives->directory()) && !@mkdir($this->archives->directory(), 0o700, true)) {
            throw new BackupException('The backup directory cannot be created.');
        }
        $this->archives->sweep(BackupArchives::RESTORE_PREFIX, BackupArchives::STALE_AFTER);
        $this->archives->sweep(BackupArchives::WORK_PREFIX, BackupArchives::STALE_AFTER);
        if (!@mkdir($dir, 0o700)) {
            throw new BackupException('The backup directory is not writable.');
        }

        return $dir;
    }

    private function resolve(string $archive): string
    {
        foreach ([$archive, $this->archives->directory().'/'.$archive] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new BackupException('No such archive.');
    }

    private function extract(string $archive, string $work, bool $allowUnencrypted): VerifiedBackup
    {
        $path = $this->resolve($archive);
        $source = new FileSource($path);
        if ($this->cipher->isEncrypted($path)) {
            if ('' === (string) $this->passphrase) {
                throw new BackupException('This archive is encrypted: set ADA_BACKUP_PASSPHRASE to the passphrase it was made with.');
            }
            $source = $this->cipher->decrypting($source, (string) $this->passphrase);
        } elseif ('' !== (string) $this->passphrase && !$allowUnencrypted) {
            // the passphrase is what tells an archive of this instance from a file somebody put there
            throw new BackupException('This archive is not encrypted although ADA_BACKUP_PASSPHRASE is set. If it was made before the passphrase was, pass --allow-unencrypted.');
        }

        $reader = new TarReader($source);
        try {
            $manifest = $this->readManifest($reader);
            $this->checkCompatibility($manifest);

            $hashes = [];
            $seen = [];
            while (null !== ($entry = $reader->next())) {
                if ($entry->isDirectory) {
                    continue;
                }
                if (isset($seen[$entry->name])) {
                    throw new BackupException('The archive holds the same entry twice: it is not trusted.');
                }
                $seen[$entry->name] = true;

                if (BackupManifest::DUMP !== $entry->name && !str_starts_with($entry->name, BackupManifest::MEDIA)) {
                    throw new BackupException('The archive holds an entry Ada does not write: it is not trusted.');
                }

                $hashes[$entry->name] = $this->store($reader, $work.'/'.$entry->name);
            }
        } finally {
            $reader->close();
        }

        return $this->check($manifest, $work, $hashes);
    }

    private function readManifest(TarReader $reader): BackupManifest
    {
        $entry = $reader->next();
        if (null === $entry || BackupManifest::FILE !== $entry->name || $entry->size > self::MAX_MANIFEST) {
            throw new BackupException('This is not an archive of Ada: it does not start with its manifest.');
        }

        $json = '';
        $reader->content(static function (string $chunk) use (&$json): void {
            $json .= $chunk;
        });

        return BackupManifest::fromJson($json);
    }

    /** the two things that make an archive unusable here, told before anything is extracted */
    private function checkCompatibility(BackupManifest $manifest): void
    {
        try {
            $key = $this->secrets->decrypt($manifest->keyCheck);
        } catch (\UnexpectedValueException) {
            $key = null;
        }
        if (null === $key || !str_starts_with($key, BackupCreator::KEY_CHECK.':')) {
            throw new BackupException('The encryption key of this instance (ADA_ENCRYPTION_KEY, or APP_SECRET without it) is not the one this backup was made with: the secrets it holds could not be read. Use the .env of the instance that was backed up.');
        }
        if (!hash_equals(BackupCreator::KEY_CHECK.':'.$manifest->digest(), $key)) {
            throw new BackupException('The manifest of this archive is not the one the backup was made with: the archive was changed since.');
        }

        $head = $this->database->codeMigrationHead();
        if ($manifest->migration !== $head) {
            throw new BackupException(\sprintf('This backup comes from Ada %s, whose schema is %s than the one of this version. Restore it with that version (ADA_VERSION=%s), then update as usual.', $manifest->adaVersion, strcmp($manifest->migration, $head) > 0 ? 'newer' : 'older', $manifest->adaVersion));
        }
    }

    /** @return string the sha256 of what was written */
    private function store(TarReader $reader, string $target): string
    {
        $dir = \dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir)) {
            throw new BackupException('The archive cannot be extracted: the backup directory is not writable.');
        }

        // 'x': an existing file or link is an error, never followed
        $handle = @fopen($target, 'x');
        if (false === $handle) {
            throw new BackupException('The archive cannot be extracted: the backup directory is not writable.');
        }

        $hash = hash_init('sha256');
        try {
            $reader->content(static function (string $chunk) use ($handle, $hash): void {
                hash_update($hash, $chunk);
                if (false === fwrite($handle, $chunk)) {
                    throw new BackupException('The archive cannot be extracted: is the disk full?');
                }
            });
        } finally {
            fclose($handle);
        }

        return hash_final($hash);
    }

    /** @param array<string, string> $hashes */
    private function check(BackupManifest $manifest, string $work, array $hashes): VerifiedBackup
    {
        if (!isset($hashes[BackupManifest::DUMP]) || !hash_equals($manifest->databaseSha256, $hashes[BackupManifest::DUMP]) || (int) filesize($work.'/'.BackupManifest::DUMP) !== $manifest->databaseSize) {
            throw new BackupException('The database dump of the archive is missing or does not match its manifest: the archive is corrupted.');
        }

        $listed = [];
        $missing = [];
        $files = 0;
        foreach ($manifest->media as $file) {
            $entry = BackupManifest::MEDIA.$file['path'];
            $listed[$entry] = true;

            if (!isset($hashes[$entry])) {
                $missing[] = $file['path'];
                continue;
            }
            if (!hash_equals($file['sha256'], $hashes[$entry]) || (int) filesize($work.'/'.$entry) !== $file['size']) {
                throw new BackupException(\sprintf('The file %s does not match its manifest: the archive is corrupted.', $file['path']));
            }
            ++$files;
        }

        foreach ($hashes as $entry => $_) {
            if (BackupManifest::DUMP !== $entry && !isset($listed[$entry])) {
                throw new BackupException('The archive holds a file its manifest does not list: it is not trusted.');
            }
        }

        return new VerifiedBackup($manifest, $files, $missing);
    }

    private function mediaIsEmpty(): bool
    {
        return !is_dir($this->mediaDir) || [] === array_diff(scandir($this->mediaDir) ?: [], ['.', '..']);
    }

    private function copyMedia(string $work, VerifiedBackup $backup): void
    {
        $root = rtrim($this->mediaDir, '/');
        if (!is_dir($root) && !@mkdir($root, 0o750, true) && !is_dir($root)) {
            throw new BackupException('The media directory cannot be created.');
        }

        foreach ($backup->manifest->media as $file) {
            $from = $work.'/'.BackupManifest::MEDIA.$file['path'];
            if (!is_file($from)) {
                continue;
            }

            $target = $this->mediaPath($root, $file['path']);
            if (!@copy($from, $target)) {
                throw new BackupException('A media file cannot be restored: is the disk full?');
            }
        }
    }

    /**
     * The destination of a restored file, its directories created one level at a time: a link already in the media
     * directory, which would carry the file out of it, stops the restoration before it creates or writes anything there.
     */
    private function mediaPath(string $root, string $relative): string
    {
        $current = $root;
        $segments = explode('/', $relative);
        $name = array_pop($segments);

        foreach ($segments as $segment) {
            $current .= '/'.$segment;
            if (is_link($current)) {
                throw new BackupException('The media directory holds a link that leaves it: nothing more is restored.');
            }
            if (!is_dir($current) && !@mkdir($current, 0o750)) {
                throw new BackupException('A media directory cannot be created.');
            }
        }

        if (is_link($current.'/'.$name)) {
            throw new BackupException('The media directory holds a link that leaves it: nothing more is restored.');
        }

        return $current.'/'.$name;
    }
}
