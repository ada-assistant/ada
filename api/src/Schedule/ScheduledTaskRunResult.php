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

namespace App\Schedule;

final readonly class ScheduledTaskRunResult
{
    public function __construct(
        public bool $success,
        public ?string $errorMessage,
        public ?string $output = null,
        public ?int $assistantMessageId = null,
    ) {
    }
}
