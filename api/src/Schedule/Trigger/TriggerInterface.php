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

use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A trigger the scheduler has to go and look at (a feed, a calendar), unlike the clock or a webhook.
 */
#[AutoconfigureTag('app.task_trigger')]
interface TriggerInterface
{
    public function type(): TaskTrigger;

    /**
     * @throws TriggerSourceMissingException when the source the task names no longer exists
     */
    public function poll(ScheduledTask $task, \DateTimeImmutable $now): TriggerPoll;
}
