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
 * An artifact with the source of one of its versions (the current one unless another was asked).
 */
final readonly class ArtifactResource
{
    public function __construct(
        public string $id,
        public string $type,
        public string $title,
        public string $privacy,
        public int $version,
        #[SerializedName('current_version')]
        public int $currentVersion,
        public string $author,
        public string $content,
        public int $size,
        #[SerializedName('conversation_id')]
        public ?string $conversationId,
        #[SerializedName('created_at')]
        public string $createdAt,
        #[SerializedName('updated_at')]
        public string $updatedAt,
        // an imported document whose text went past what is kept: the source is its beginning only
        public bool $truncated = false,
    ) {
    }
}
