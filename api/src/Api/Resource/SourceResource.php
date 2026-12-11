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

final readonly class SourceResource
{
    public function __construct(
        public string $name,
        public string $reference,
        public string $snippet,
        // the number the answer cites it with, e.g. 2 for "[2]"
        public int $index,
        public string $host,
    ) {
    }
}
