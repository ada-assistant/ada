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

final readonly class NotificationResource
{
    /**
     * @param string|null $url a path inside the SPA
     */
    public function __construct(
        public int $id,
        public string $kind,
        public string $title,
        public ?string $body,
        public ?string $url,
        public string $importance,
        public bool $read,
        #[SerializedName('created_at')]
        public string $createdAt,
        #[SerializedName('conversation_uuid')]
        public ?string $conversationUuid,
    ) {
    }
}
