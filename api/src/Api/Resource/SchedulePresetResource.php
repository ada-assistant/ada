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

namespace App\Api\Resource;

/**
 * A one-click draft, already translated: the SPA prefills the new-task form with it.
 */
final readonly class SchedulePresetResource
{
    public function __construct(
        public string $id,
        public string $icon,
        public string $title,
        public string $description,
        public string $prompt,
        public string $frequency,
        public ?string $time,
        /** @var list<int> */
        public array $weekdays,
    ) {
    }
}
