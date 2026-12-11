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

namespace App\Ai\Subagent;

/**
 * What a delegated sub-task hands back: one text report, plus the usage the runner already
 * metered (kept for logging and tests).
 */
final readonly class SubagentResult
{
    public function __construct(
        public string $report,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
    ) {
    }
}
