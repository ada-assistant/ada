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

final readonly class AdminUsageResource
{
    /**
     * @param list<UsageRowResource> $rows
     */
    public function __construct(
        public array $rows,
        public UsageRowResource $total,
        public string $currency,
        public string $from,
        public string $to,
    ) {
    }
}
