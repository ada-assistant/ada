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

final readonly class ProjectSummaryResource
{
    public function __construct(
        public ?int $id,
        public string $name,
        public ?string $description,
        #[SerializedName('conversation_count')]
        public int $conversationCount,
        #[SerializedName('last_activity_at')]
        public ?string $lastActivityAt,
    ) {
    }
}
