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
use App\Enum\TaskNotifyMode;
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

    public TaskNotifyMode $notifyMode = TaskNotifyMode::ALWAYS;

    public bool $remember = false;

    // only read for a SCHEDULE trigger
    public ?ScheduleFrequency $frequency = null;

    public ?\DateTimeImmutable $onceAt = null;

    // "HH:MM"
    public ?string $time = null;

    /** @var list<int> cron dow: 0 = Sunday … 6 = Saturday */
    public array $weekdays = [];

    public ?int $intervalHours = null;

    public ?int $minute = null;

    // "1".."28" or "last"
    public ?string $dayOfMonth = null;

    // null keeps the task's own, else the owner's
    public ?string $timezone = null;

    // a local date: the task runs through the end of that day
    public ?\DateTimeImmutable $endsOn = null;
}
