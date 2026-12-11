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
 * The task a scheduled conversation belongs to, enough for the "see the task" footer.
 */
final readonly class ScheduledTaskLinkResource
{
    public function __construct(
        public int $id,
        public string $title,
        #[SerializedName('schedule_label')]
        public string $scheduleLabel,
    ) {
    }
}
