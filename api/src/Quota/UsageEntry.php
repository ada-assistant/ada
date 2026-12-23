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

namespace App\Quota;

use App\Enum\UsageSource;

/**
 * One billable call, as the provider reported it, and what it was weighted to against a quota.
 */
final readonly class UsageEntry
{
    public function __construct(
        public ?int $userId,
        public UsageSource $source,
        public string $tier,
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cachedInputTokens = 0,
        public int $weightedInputTokens = 0,
        public int $weightedOutputTokens = 0,
    ) {
    }
}
