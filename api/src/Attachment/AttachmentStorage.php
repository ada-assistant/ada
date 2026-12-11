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

namespace App\Attachment;

use App\Entity\MessageAttachment;
use App\Enum\AttachmentKind;
use App\Enum\MediaKind;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Where an attachment's bytes live: <media dir>/uploads/<last two uuid chars>/<uuid>.<ext>. The path
 * depends on the uuid alone, for the reason given on GeneratedMediaStorage. The extension is the one
 * of the detected type, never the user's.
 */
final readonly class AttachmentStorage
{
    public function __construct(
        #[Autowire('%ada.media_dir%')]
        private string $dir,
        private Filesystem $filesystem,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function write(MessageAttachment $attachment, string $sourcePath): void
    {
        try {
            $this->filesystem->copy($sourcePath, $this->path($attachment), true);
        } catch (\Throwable $e) {
            $this->logger?->error('An attachment could not be written to the media directory.', ['attachment_uuid' => $attachment->getUuid()->toRfc4122(), 'size' => $attachment->getByteSize(), 'exception' => $e]);

            throw $e;
        }
    }

    public function path(MessageAttachment $attachment): string
    {
        $uuid = $attachment->getUuid()->toRfc4122();

        return \sprintf('%s/uploads/%s/%s.%s', rtrim($this->dir, '/'), substr($uuid, -2), $uuid, $this->extension($attachment));
    }

    public function delete(MessageAttachment $attachment): void
    {
        try {
            $this->filesystem->remove($this->path($attachment));
        } catch (\Throwable $e) {
            // an orphaned file is a leak of the user's content that no row points at any more
            $this->logger?->error('An attachment file could not be deleted.', ['attachment_uuid' => $attachment->getUuid()->toRfc4122(), 'exception' => $e]);

            throw $e;
        }
    }

    private function extension(MessageAttachment $attachment): string
    {
        if (AttachmentKind::Image === $attachment->getKind()) {
            return MediaKind::extensionForMime($attachment->getMimeType());
        }

        $office = OfficeFormat::tryFrom($attachment->getMimeType());
        if (null !== $office) {
            return $office->extension();
        }

        return 'application/pdf' === $attachment->getMimeType() ? 'pdf' : 'txt';
    }
}
