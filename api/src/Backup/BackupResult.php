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

final readonly class BackupResult
{
    public function __construct(
        public BackupArchive $archive,
        public int $files,
        public float $seconds,
        public int $pruned,
    ) {
    }
}
