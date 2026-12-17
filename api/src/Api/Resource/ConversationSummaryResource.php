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

final readonly class ConversationSummaryResource
{
    public function __construct(
        public ?int $id,
        public string $uuid,
        public ?string $title,
        #[SerializedName('title_pending')]
        public bool $titlePending,
        public bool $favorite,
        public bool $unread,
        public bool $scheduled,
        #[SerializedName('project_id')]
        public ?int $projectId,
        #[SerializedName('last_activity_at')]
        public ?string $lastActivityAt,
        // an assistant turn is running (the last message is the user's)
        public bool $responding = false,
        // `web`, `cli` (started from the `ada` terminal client), `direct` or `shared` (held in a messaging app)
        public string $surface = 'web',
        public bool $archived = false,
        // the messaging app a `direct` or `shared` conversation is held in
        public ?string $channel = null,
    ) {
    }
}
