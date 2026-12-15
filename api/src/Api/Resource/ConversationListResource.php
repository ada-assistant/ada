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

final readonly class ConversationListResource
{
    /**
     * @param list<ConversationSummaryResource> $favorites only on the first page (offset 0)
     * @param list<ConversationSummaryResource> $recents
     */
    public function __construct(
        public array $favorites,
        public array $recents,
        #[SerializedName('has_more')]
        public bool $hasMore,
        #[SerializedName('unread_total')]
        public int $unreadTotal,
        public int $badge,
    ) {
    }
}
