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

final readonly class ConversationPageResource
{
    /**
     * @param list<ConversationSummaryResource> $items most recent activity first, favourites included
     * @param int                               $total every conversation the filters match, not this page's
     */
    public function __construct(
        public array $items,
        #[SerializedName('has_more')]
        public bool $hasMore,
        public int $total,
    ) {
    }
}
