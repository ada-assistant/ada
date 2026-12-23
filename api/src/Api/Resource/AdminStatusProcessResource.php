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

final readonly class AdminStatusProcessResource
{
    public function __construct(
        public string $kind,
        public string $host,
        public string $serves,
        public bool $alive,
        public int $beat_seconds_ago,
        public ?int $busy_for_seconds,
    ) {
    }
}
