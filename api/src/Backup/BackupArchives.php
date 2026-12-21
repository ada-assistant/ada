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

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** the archives of the backup directory: only files that carry the name Ada gives them are listed, kept or deleted */
final readonly class BackupArchives
{
    private const string PATTERN = '/^ada-backup-(\d{8})-(\d{6})Z-([A-Za-z0-9._-]+)\.tar(\.enc)?$/';

    public function __construct(
        #[Autowire('%ada.backup_dir%')]
        private string $dir,
    ) {
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public static function fileName(\DateTimeImmutable $at, string $version, bool $encrypted): string
    {
        $version = 1 === preg_match('/^[A-Za-z0-9._-]+$/', $version) ? $version : 'dev';

        return \sprintf('ada-backup-%sZ-%s.tar%s', $at->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His'), $version, $encrypted ? '.enc' : '');
    }

    /** @return list<BackupArchive> the newest first */
    public function all(): array
    {
        $archives = [];
        foreach (@scandir($this->dir) ?: [] as $name) {
            $path = $this->dir.'/'.$name;
            if (1 !== preg_match(self::PATTERN, $name, $m) || !is_file($path) || is_link($path)) {
                continue;
            }

            $archives[] = new BackupArchive(
                $path,
                $name,
                (int) filesize($path),
                $m[3],
                '.enc' === ($m[4] ?? ''),
                \DateTimeImmutable::createFromFormat('Ymd His', $m[1].' '.$m[2], new \DateTimeZone('UTC')) ?: new \DateTimeImmutable('@0'),
            );
        }

        usort($archives, static fn (BackupArchive $a, BackupArchive $b): int => strcmp($b->name, $a->name));

        return $archives;
    }

    /** @return int how many were deleted: everything beyond the $keep newest */
    public function prune(int $keep): int
    {
        $deleted = 0;
        foreach (\array_slice($this->all(), max(1, $keep)) as $archive) {
            if (@unlink($archive->path)) {
                ++$deleted;
            }
        }

        return $deleted;
    }
}
