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

use App\Enum\ScheduleFrequency;
use App\Enum\TaskTrigger;

final class ScheduledTaskFormModel
{
    public ?string $title = null;

    public ?string $description = null;

    public ?string $prompt = null;

    // the mapper resolves an unconfigured tier
    public ?string $model = null;

    // the mapper resolves an unknown mode against the selected tier's model
    public ?string $reasoning = null;

    public TaskTrigger $trigger = TaskTrigger::SCHEDULE;

    // null = any feed / every calendar of the owner
    public ?int $feedId = null;

    public ?int $calendarId = null;

    public ?int $minutesBefore = null;

    /** @var list<string> */
    public array $keywords = [];

    // only read for a SCHEDULE trigger
    public ?ScheduleFrequency $frequency = null;

    public ?\DateTimeImmutable $onceAt = null;

    // "HH:MM"
    public ?string $time = null;

    /** cron dow: 0 = Sunday … 6 = Saturday */
    public ?int $weekday = null;

    /** set when the source cron expression can't be represented by the simple UI */
    public bool $hasAdvancedCron = false;
}
