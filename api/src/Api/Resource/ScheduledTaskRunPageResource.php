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

final readonly class ScheduledTaskRunPageResource
{
    /**
     * @param list<ScheduledTaskRunResource> $runs newest first
     */
    public function __construct(
        public array $runs,
        #[SerializedName('has_more')]
        public bool $hasMore,
    ) {
    }
}
