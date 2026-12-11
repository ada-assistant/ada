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

/** a calendar or feed a task read in its recent runs; `status` is the source's own sync status */
final readonly class SourceReadResource
{
    public function __construct(
        /** @var 'calendar'|'feed' */
        public string $type,
        public int $id,
        public string $label,
        /** @var 'ok'|'error'|'unknown' */
        public string $status,
    ) {
    }
}
