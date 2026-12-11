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

/** A feed and its five most recent entries, read live. */
final readonly class FeedDetailResource
{
    /**
     * @param list<FeedEntryResource> $entries
     * @param list<UsedByResource>    $usedBy
     */
    public function __construct(
        public FeedResource $feed,
        public array $entries,
        #[SerializedName('used_by')]
        public array $usedBy,
    ) {
    }
}
