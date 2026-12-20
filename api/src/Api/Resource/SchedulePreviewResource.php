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

use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * What a schedule form would save: its sentence and its next runs, computed by the server.
 */
final readonly class SchedulePreviewResource
{
    /**
     * @param list<string> $upcomingRunAt
     */
    public function __construct(
        public string $label,
        #[SerializedName('upcoming_run_at')]
        public array $upcomingRunAt,
    ) {
    }
}
