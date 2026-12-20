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
        // the task looked and had nothing to report: `output` is then its reason, and no bubble was written
        public bool $silent = false,
        /** @var list<array<string, mixed>> what the turn did, kept for a silent run */
        public array $steps = [],
    ) {
    }

    /**
     * @param list<array<string, mixed>> $steps
     */
    public static function silent(string $reason, array $steps): self
    {
        return new self(true, null, $reason, null, true, $steps);
    }
}
