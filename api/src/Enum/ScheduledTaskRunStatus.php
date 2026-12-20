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

namespace App\Enum;

use Symfony\Component\Translation\TranslatableMessage;

enum ScheduledTaskRunStatus: string
{
    case RUNNING = 'running';
    case SUCCESS = 'success';
    case FAILURE = 'failure';
    // the task looked and had nothing to report: a finished run, never a delivered one
    case SILENT = 'silent';

    public function label(): TranslatableMessage
    {
        return new TranslatableMessage(match ($this) {
            self::RUNNING => 'enum.task_run_status.running',
            self::SUCCESS => 'enum.task_run_status.success',
            self::FAILURE => 'enum.task_run_status.failure',
            self::SILENT => 'enum.task_run_status.silent',
        });
    }
}
