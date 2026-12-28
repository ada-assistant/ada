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

namespace App\Artifact;

use App\Attachment\OfficeFormat;
use App\Entity\Artifact;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Where the file of an imported document is kept, beside the text read from it.
 */
final readonly class UploadedFileStorage
{
    public function __construct(
        #[Autowire('%ada.media_dir%')]
        private string $dir,
        private Filesystem $filesystem,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function write(Artifact $artifact, string $sourcePath): void
    {
        $this->filesystem->copy($sourcePath, $this->path($artifact), true);
    }

    public function path(Artifact $artifact): string
    {
        $uuid = $artifact->getUuid()->toRfc4122();

        return \sprintf('%s/documents/%s/%s.%s', rtrim($this->dir, '/'), substr($uuid, -2), $uuid, self::extension((string) $artifact->getFileMime()));
    }

    public function delete(Artifact $artifact): void
    {
        if (null === $artifact->getFileMime()) {
            return;
        }

        try {
            $this->filesystem->remove($this->path($artifact));
        } catch (\Throwable $e) {
            // an orphaned file is a leak of the user's content that no row points at any more
            $this->logger?->error('The file of an imported document could not be deleted.', ['artifact_uuid' => $artifact->getUuid()->toRfc4122(), 'exception' => $e]);

            throw $e;
        }
    }

    public static function extension(string $mime): string
    {
        return OfficeFormat::tryFrom($mime)?->extension() ?? ('application/pdf' === $mime ? 'pdf' : 'txt');
    }
}
