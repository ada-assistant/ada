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

namespace App\Schedule\Trigger;

final class TriggerOccurrence
{
    /**
     * The instant a trigger fired, to the second: it is the idempotence key of the run
     * (`task_id`, `scheduled_for`), and the column keeps no more.
     */
    public static function at(\DateTimeInterface $at): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at->format('Y-m-d\TH:i:sP'));
    }
}
