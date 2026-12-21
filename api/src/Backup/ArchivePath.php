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

/** the one rule for a path that comes out of an archive: relative, plain, under the directory it is extracted to */
final class ArchivePath
{
    private const int MAX_LENGTH = 255;

    /** @throws BackupException */
    public static function assertSafe(string $path): string
    {
        if ('' === $path || \strlen($path) > self::MAX_LENGTH) {
            throw new BackupException('The archive holds an entry with an empty or too long name.');
        }

        if ('/' === $path[0] || str_contains($path, "\0") || str_contains($path, '\\') || 1 === preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new BackupException('The archive holds an entry whose name is not a plain relative path: it is not trusted.');
        }

        foreach (explode('/', rtrim($path, '/')) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                throw new BackupException('The archive holds an entry that climbs out of its directory: it is not trusted.');
            }
        }

        return $path;
    }
}
