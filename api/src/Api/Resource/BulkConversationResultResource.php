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

final readonly class BulkConversationResultResource
{
    /**
     * @param list<string> $done    uuids the action was applied to
     * @param list<string> $skipped uuids left alone: unknown, someone else's, or not concerned by the action
     */
    public function __construct(
        public array $done,
        public array $skipped,
    ) {
    }
}
