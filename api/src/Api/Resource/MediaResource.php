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

namespace App\Api\Resource;

use App\Entity\MessageAttachment;
use App\Enum\AttachmentKind;

/**
 * A generated image, sound, video or file as the SPA sees it: an id, its kind and where to load it from
 * (same origin, so the session cookie authenticates the <img>, <audio>, <video> or download link).
 * A file also carries its name and size. Also what a user's own attachment looks like (another route, same shape).
 */
final readonly class MediaResource
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $url,
        public ?string $filename = null,
        public ?int $size = null,
    ) {
    }

    public static function ofAttachment(MessageAttachment $attachment): self
    {
        $uuid = $attachment->getUuid()->toRfc4122();

        return new self($uuid, AttachmentKind::Image === $attachment->getKind() ? 'image' : 'file', '/api/web/attachments/'.$uuid, $attachment->getFilename(), $attachment->getByteSize());
    }

    public static function of(string $uuid, string $kind, ?string $filename = null, ?int $size = null): self
    {
        return new self($uuid, $kind, '/api/web/media/'.$uuid, $filename, $size);
    }
}
