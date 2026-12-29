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

namespace App\Api\Presenter;

use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Tier\ConfiguredTiers;
use App\Api\Resource\ApprovalResource;
use App\Api\Resource\ConversationDetailResource;
use App\Api\Resource\ConversationSourceTaskResource;
use App\Api\Resource\ConversationSummaryResource;
use App\Api\Resource\MessagePageResource;
use App\Api\Resource\RunningTurnResource;
use App\Api\Resource\ScheduledTaskLinkResource;
use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Entity\User;
use App\Memory\WithheldPrivateFacts;
use App\Repository\ChatMessageRepository;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ToolApprovalRequestRepository;
use App\Schedule\ScheduleLabelFormatter;
use Symfony\AI\Platform\Message\Role;

final readonly class ConversationPresenter
{
    public const int MESSAGE_PAGE_SIZE = 50;

    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private ToolApprovalRequestRepository $toolApprovalRequestRepository,
        private MessagePresenter $messagePresenter,
        private ApprovalPresenter $approvalPresenter,
        private ConfiguredTiers $configuredTiers,
        private WithheldPrivateFacts $withheldPrivateFacts,
        private ScheduledTaskRepository $scheduledTaskRepository,
        private ScheduleLabelFormatter $scheduleLabelFormatter,
        private RunningTurnStore $runningTurns,
    ) {
    }

    public function summary(Conversation $conversation): ConversationSummaryResource
    {
        return $this->summaries([$conversation])[0];
    }

    /**
     * One query for the whole page tells which of them are mid-turn.
     *
     * @param list<Conversation> $conversations
     *
     * @return list<ConversationSummaryResource>
     */
    public function summaries(array $conversations): array
    {
        $ids = array_values(array_filter(array_map(static fn (Conversation $c): ?int => $c->getId(), $conversations)));
        $responding = array_flip($this->chatMessageRepository->findAwaitingReplyIds($ids));

        return array_map(fn (Conversation $c): ConversationSummaryResource => $this->summaryOf($c, isset($responding[$c->getId()])), $conversations);
    }

    private function summaryOf(Conversation $conversation, bool $responding): ConversationSummaryResource
    {
        return new ConversationSummaryResource(
            $conversation->getId(),
            (string) $conversation->getUuid(),
            $conversation->getTitle(),
            $conversation->isTitlePending(),
            $conversation->isFavorite(),
            $conversation->isUnread(),
            $conversation->isScheduled(),
            $conversation->getProject()?->getId(),
            $conversation->getLastActivityAt()?->format(\DATE_ATOM),
            $responding,
            $conversation->getSurface()->value,
            $conversation->isArchived(),
            $conversation->getChannel(),
        );
    }

    public function detail(Conversation $conversation, User $viewer): ConversationDetailResource
    {
        $summary = $this->summaryOf($conversation, false);
        $page = $this->messages($conversation, null);
        $tier = [] === $this->configuredTiers->all() ? null : $this->configuredTiers->resolveFor($conversation);
        $awaitingReply = Role::User->value === $this->chatMessageRepository->findLastRole($conversation);

        return new ConversationDetailResource(
            $summary->id,
            $summary->uuid,
            $summary->title,
            $summary->titlePending,
            $summary->favorite,
            $summary->unread,
            $summary->scheduled,
            $summary->projectId,
            $summary->lastActivityAt,
            $conversation->getModel(),
            $conversation->getReasoning(),
            (null === $tier ? $conversation->getPrivacy() : $tier->privacy)->value,
            $conversation->isReadOnly(),
            $conversation->getCreatedAt()?->format(\DATE_ATOM),
            $page->messages,
            $page->hasMore,
            $this->pendingApprovals($conversation, $viewer->getLocale()),
            $awaitingReply,
            $conversation->isTemporary() ? 0 : $this->withheldPrivateFacts->count($tier, $viewer, $conversation),
            $this->scheduledTaskLink($conversation, $viewer),
            $conversation->getSurface()->value,
            $conversation->getContextTokens(),
            $awaitingReply ? $this->runningTurn($conversation) : null,
            $conversation->isTemporary(),
            $summary->archived,
            $summary->channel,
            $this->sourceTask($conversation),
        );
    }

    private function sourceTask(Conversation $conversation): ?ConversationSourceTaskResource
    {
        $run = $conversation->getSourceTaskRun();
        $task = $run?->getTask();

        return null === $run || null === $task ? null : new ConversationSourceTaskResource((int) $task->getId(), (int) $run->getId(), (string) $task->getTitle());
    }

    private function runningTurn(Conversation $conversation): ?RunningTurnResource
    {
        $id = $conversation->getId();
        $running = null === $id ? null : $this->runningTurns->get($id);

        return null === $running ? null : new RunningTurnResource($running['stream_id'], $this->messagePresenter->steps($running['steps']), $running['resumes'] ?? null);
    }

    private function scheduledTaskLink(Conversation $conversation, User $viewer): ?ScheduledTaskLinkResource
    {
        if (!$conversation->isScheduled()) {
            return null;
        }

        $task = $this->scheduledTaskRepository->findOneByConversation($conversation);
        if (null === $task || null === $task->getId()) {
            return null;
        }

        return new ScheduledTaskLinkResource($task->getId(), (string) $task->getTitle(), $this->scheduleLabelFormatter->format($task, $viewer->getLocale()));
    }

    public function messages(Conversation $conversation, ?int $beforeId): MessagePageResource
    {
        // one row over the page: cheaper than a second COUNT
        $rows = $this->chatMessageRepository->findRecentForDisplay($conversation, self::MESSAGE_PAGE_SIZE + 1, $beforeId);
        $hasMore = \count($rows) > self::MESSAGE_PAGE_SIZE;

        return new MessagePageResource(
            $this->messagePresenter->presentAll(\array_slice($rows, $hasMore ? 1 : 0)),
            $hasMore,
        );
    }

    /**
     * @return list<ApprovalResource>
     */
    public function pendingApprovals(Conversation $conversation, ?string $locale): array
    {
        return array_map(
            fn (ToolApprovalRequest $request): ApprovalResource => $this->approvalPresenter->present($request, $locale),
            $this->toolApprovalRequestRepository->findPendingByConversation($conversation),
        );
    }
}
