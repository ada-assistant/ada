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

final readonly class TaskDraftResponseResource
{
    /**
     * @param list<string> $understood the fields the model deduced; empty when only the text could be kept
     */
    public function __construct(
        public TaskDraftResource $draft,
        public array $understood,
    ) {
    }
}
