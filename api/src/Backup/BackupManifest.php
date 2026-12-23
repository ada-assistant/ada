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

/** what an archive says about itself, written first in it and checked before anything is restored */
final readonly class BackupManifest
{
    public const int FORMAT = 2;
    public const string FILE = 'manifest.json';
    public const string DUMP = 'database.dump';
    public const string MEDIA = 'media/';

    /**
     * @param list<array{path: string, size: int, sha256: string}> $media    paths relative to the media directory
     * @param list<string>                                         $excluded tables whose data is not in the dump
     */
    public function __construct(
        public string $createdAt,
        public string $adaVersion,
        public string $migration,
        public string $postgresVersion,
        public int $databaseSize,
        public string $databaseSha256,
        public array $media,
        public array $excluded,
        public string $keyCheck,
    ) {
    }

    public function toJson(): string
    {
        return json_encode([...$this->content(), 'key_check' => $this->keyCheck], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    /**
     * What `key_check` vouches for: every digest and size the restoration trusts. An archive in clear is a file
     * anyone who holds it can rewrite, digests included; only the instance's key can sign this.
     */
    public function digest(): string
    {
        return hash('sha256', json_encode($this->content(), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    public function withKeyCheck(string $keyCheck): self
    {
        return new self($this->createdAt, $this->adaVersion, $this->migration, $this->postgresVersion, $this->databaseSize, $this->databaseSha256, $this->media, $this->excluded, $keyCheck);
    }

    /**
     * @return array<string, mixed>
     */
    private function content(): array
    {
        return [
            'format' => self::FORMAT,
            'created_at' => $this->createdAt,
            'ada_version' => $this->adaVersion,
            'migration' => $this->migration,
            'postgres_version' => $this->postgresVersion,
            'database' => ['size' => $this->databaseSize, 'sha256' => $this->databaseSha256],
            'media' => $this->media,
            'excluded_tables' => $this->excluded,
        ];
    }

    /** @throws BackupException */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BackupException('The manifest of the archive is not valid JSON.');
        }

        if (!\is_array($data) || self::FORMAT !== ($data['format'] ?? null)) {
            throw new BackupException('The archive is not in a format this version of Ada knows.');
        }

        $database = $data['database'] ?? null;
        $media = $data['media'] ?? null;
        $excluded = $data['excluded_tables'] ?? null;

        if (!\is_string($data['created_at'] ?? null) || !\is_string($data['ada_version'] ?? null) || !\is_string($data['migration'] ?? null)
            || !\is_string($data['postgres_version'] ?? null) || !\is_string($data['key_check'] ?? null)
            || !\is_array($database) || !\is_int($database['size'] ?? null) || !\is_string($database['sha256'] ?? null)
            || !\is_array($media) || !\is_array($excluded)) {
            throw new BackupException('The manifest of the archive is incomplete.');
        }

        $files = [];
        foreach ($media as $file) {
            if (!\is_array($file) || !\is_string($file['path'] ?? null) || !\is_int($file['size'] ?? null) || !\is_string($file['sha256'] ?? null)) {
                throw new BackupException('The manifest of the archive lists a file that is not valid.');
            }
            $files[] = ['path' => ArchivePath::assertSafe($file['path']), 'size' => $file['size'], 'sha256' => $file['sha256']];
        }

        return new self(
            $data['created_at'],
            $data['ada_version'],
            $data['migration'],
            $data['postgres_version'],
            $database['size'],
            $database['sha256'],
            $files,
            array_values(array_filter($excluded, \is_string(...))),
            $data['key_check'],
        );
    }
}
