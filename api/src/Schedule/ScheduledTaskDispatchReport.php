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

use App\Entity\ScheduledTask;

final readonly class ScheduledTaskDispatchReport
{
    /**
     * @param list<ScheduledTask>                                 $dispatched
     * @param list<array{task: ScheduledTask, error: \Throwable}> $failures
     */
    public function __construct(
        public array $dispatched,
        public array $failures,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->dispatched && [] === $this->failures;
    }
}
