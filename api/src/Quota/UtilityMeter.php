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
 * The meter of a one-shot internal call (OneShotLlm): counted for the instance, billed to nobody.
 */
class UtilityMeter
{
    public function __construct(
        private readonly UsageRecorder $recorder,
    ) {
    }

    /**
     * @return \Closure(int, int, int): void
     */
    public function of(string $model, string $tier = ''): \Closure
    {
        return fn (int $input, int $output, int $cached) => $this->recorder->record(new UsageEntry(null, UsageSource::UTILITY, $tier, $model, $input, $output, $cached));
    }
}
