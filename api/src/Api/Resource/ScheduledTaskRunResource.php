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

final readonly class ScheduledTaskRunResource
{
    public function __construct(
        public ?int $id,
        public string $status,
        #[SerializedName('started_at')]
        public string $startedAt,
        #[SerializedName('finished_at')]
        public ?string $finishedAt,
        #[SerializedName('duration_ms')]
        public ?int $durationMs,
        #[SerializedName('error_message')]
        public ?string $errorMessage,
        // the first lines of the answer as plain text; the full one is the run's message
        public ?string $excerpt,
        #[SerializedName('conversation_uuid')]
        public ?string $conversationUuid,
        #[SerializedName('conversation_id')]
        public ?int $conversationId,
        // what started it: schedule, feed, calendar, webhook, or manual
        public string $trigger = 'manual',
    ) {
    }
}
