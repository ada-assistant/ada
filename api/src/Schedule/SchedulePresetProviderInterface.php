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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.schedule_preset_provider')]
interface SchedulePresetProviderInterface
{
    /**
     * @return iterable<SchedulePreset>
     */
    public function presets(): iterable;
}
