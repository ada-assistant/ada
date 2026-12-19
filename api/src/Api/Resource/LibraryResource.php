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

final readonly class LibraryResource
{
    /**
     * @param list<LibraryItemResource> $items        most recent first
     * @param int                       $storageUsed  bytes
     * @param int                       $storageLimit bytes
     * @param bool                      $truncated    more exists than is listed: the space counts it all the same
     */
    public function __construct(
        public array $items,
        #[SerializedName('storage_used')]
        public int $storageUsed,
        #[SerializedName('storage_limit')]
        public int $storageLimit,
        public bool $truncated = false,
    ) {
    }
}
