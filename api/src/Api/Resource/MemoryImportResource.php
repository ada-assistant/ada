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

final readonly class MemoryImportResource
{
    public function __construct(
        // facts added to the inbox: the next maintenance pass files them into themes
        public int $imported,
        // empty, too long, or already in the memory word for word
        public int $skipped,
    ) {
    }
}
