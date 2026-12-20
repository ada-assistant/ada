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

/**
 * A one-click "new scheduled task" draft (?preset=<id>), prefilling the form with a title,
 * description, prompt and schedule. A preset's prompt typically references a skill carrying the
 * actual composition logic.
 */
final readonly class SchedulePreset
{
    public function __construct(
        public string $id,
        public string $icon,
        public string $titleKey,
        public string $descriptionKey,
        public string $promptKey,
        public ScheduleFrequency $frequency,
        public ?string $time,
        /** @var list<int> */
        public array $weekdays,
        // matched against SetupAwareToolRegistry::isSkillSetUp() to hide the preset from the
        // catalog until its dependency (e.g. a configured calendar) is set up; null = always shown
        public ?string $requiresSetupKey = null,
    ) {
    }
}
