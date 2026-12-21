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

/** what an archive was found to be: its manifest, the files it carries and the ones the manifest lists that it lacks */
final readonly class VerifiedBackup
{
    /** @param list<string> $missing paths of media files the manifest lists and the archive does not hold */
    public function __construct(
        public BackupManifest $manifest,
        public int $files,
        public array $missing,
    ) {
    }
}
