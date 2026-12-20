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
 * One run as its own page shows it: the bubble it wrote, rendered like a chat message.
 */
final readonly class ScheduledTaskRunDetailResource
{
    public function __construct(
        public ScheduledTaskRunResource $run,
        #[SerializedName('task_id')]
        public int $taskId,
        #[SerializedName('task_title')]
        public string $taskTitle,
        // null for a run from before runs pointed at their message: `output` is then all there is
        public ?MessageResource $message,
        public ?string $output,
        // what a silent run did, kept in place of a bubble
        /** @var list<StepResource> */
        public array $steps,
        // third-party content (article titles, a webhook body): the page shows it as plain text
        #[SerializedName('trigger_payload')]
        public ?string $triggerPayload,
        #[SerializedName('previous_id')]
        public ?int $previousId,
        #[SerializedName('next_id')]
        public ?int $nextId,
    ) {
    }
}
