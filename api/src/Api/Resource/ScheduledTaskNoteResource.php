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
 * What a task wrote for its next run. Model-written from content it read: the page shows it as text.
 */
final readonly class ScheduledTaskNoteResource
{
    public function __construct(
        public string $content,
        #[SerializedName('updated_at')]
        public ?string $updatedAt,
    ) {
    }
}
