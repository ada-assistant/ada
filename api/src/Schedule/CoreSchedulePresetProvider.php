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

final class CoreSchedulePresetProvider implements SchedulePresetProviderInterface
{
    public function presets(): iterable
    {
        yield new SchedulePreset(
            id: 'daily-briefing',
            icon: 'lucide:sun',
            titleKey: 'scheduled_task.preset.daily_briefing.title',
            descriptionKey: 'scheduled_task.preset.daily_briefing.description',
            promptKey: 'scheduled_task.preset.daily_briefing.prompt',
            frequency: ScheduleFrequency::DAILY,
            time: '08:00',
            weekday: null,
        );

        yield new SchedulePreset(
            id: 'evening-preview',
            icon: 'lucide:moon',
            titleKey: 'scheduled_task.preset.evening_preview.title',
            descriptionKey: 'scheduled_task.preset.evening_preview.description',
            promptKey: 'scheduled_task.preset.evening_preview.prompt',
            frequency: ScheduleFrequency::DAILY,
            time: '21:00',
            weekday: null,
        );
    }
}
