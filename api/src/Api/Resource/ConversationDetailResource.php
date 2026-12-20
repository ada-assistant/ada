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

final readonly class ConversationDetailResource
{
    /**
     * @param list<MessageResource>  $messages
     * @param list<ApprovalResource> $pendingApprovals
     */
    public function __construct(
        public ?int $id,
        public string $uuid,
        public ?string $title,
        #[SerializedName('title_pending')]
        public bool $titlePending,
        public bool $favorite,
        public bool $unread,
        public bool $scheduled,
        #[SerializedName('project_id')]
        public ?int $projectId,
        #[SerializedName('last_activity_at')]
        public ?string $lastActivityAt,
        public ?string $model,
        public ?string $reasoning,
        public string $privacy,
        #[SerializedName('read_only')]
        public bool $readOnly,
        #[SerializedName('created_at')]
        public ?string $createdAt,
        public array $messages,
        #[SerializedName('has_more_messages')]
        public bool $hasMoreMessages,
        #[SerializedName('pending_approvals')]
        public array $pendingApprovals,
        #[SerializedName('awaiting_reply')]
        public bool $awaitingReply,
        #[SerializedName('withheld_private_fact_count')]
        public int $withheldPrivateFactCount,
        #[SerializedName('scheduled_task')]
        public ?ScheduledTaskLinkResource $scheduledTask = null,
        public string $surface = 'web',
        // prompt + completion of the last request, null until a turn reported it and after a fold
        #[SerializedName('context_tokens')]
        public ?int $contextTokens = null,
        // the steps of the turn being answered, which the persisted rows only carry once it is over
        #[SerializedName('running_turn')]
        public ?RunningTurnResource $runningTurn = null,
        // no long-term memory, in no list, deleted a day after its last activity
        public bool $temporary = false,
        public bool $archived = false,
        // the messaging app a `direct` or `shared` conversation is held in
        public ?string $channel = null,
        // the scheduled run a conversation was opened to talk about
        #[SerializedName('source_task')]
        public ?ConversationSourceTaskResource $sourceTask = null,
    ) {
    }
}
