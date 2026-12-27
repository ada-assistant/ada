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

use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * One thing the assistant made for the user, living artifact or generated file alike.
 */
final readonly class LibraryItemResource
{
    /**
     * @param 'artifact'|'media' $kind
     * @param string             $type    an artifact type (document, slides, html, svg, diagram, code, upload) or a media kind (image, audio, video, file)
     * @param ?string            $url     where the bytes of a generated file are; an artifact is read through its own routes
     * @param ?int               $version the current version of an artifact
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $type,
        public string $title,
        public int $size,
        #[SerializedName('updated_at')]
        public string $updatedAt,
        public ?string $url = null,
        public ?int $version = null,
        #[SerializedName('conversation_id')]
        public ?string $conversationId = null,
    ) {
    }
}
