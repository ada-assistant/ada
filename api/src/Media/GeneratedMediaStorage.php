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

namespace App\Media;

use App\Entity\GeneratedMedia;
use App\Enum\MediaKind;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Where the bytes of a GeneratedMedia live: <dir>/<last two uuid chars>/<uuid>.<ext>. Nothing
 * under <dir> is ever served by the web server — App\Controller\Api\Web\MediaController checks
 * ownership first. The path depends on the uuid alone: removing a user nulls its id before
 * postRemove fires, so an owner-based path could no longer be found to delete.
 */
final readonly class GeneratedMediaStorage
{
    public function __construct(private string $dir, private Filesystem $filesystem)
    {
    }

    public function write(GeneratedMedia $media, string $bytes): void
    {
        $this->filesystem->dumpFile($this->path($media), $bytes);
    }

    public function path(GeneratedMedia $media): string
    {
        $uuid = $media->getUuid()->toRfc4122();

        // the tail of a v7 uuid is random, which spreads the files over 256 folders
        return \sprintf('%s/%s/%s.%s', rtrim($this->dir, '/'), substr($uuid, -2), $uuid, MediaKind::extensionForMime($media->getMimeType()));
    }

    public function delete(GeneratedMedia $media): void
    {
        $this->filesystem->remove($this->path($media));
    }
}
