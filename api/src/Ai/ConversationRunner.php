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

namespace App\Ai;

use App\Ai\Event\ConversationTurnEnded;
use App\Ai\History\ApprovalResumption;
use App\Ai\History\ApprovedCallRunner;
use App\Ai\History\ConversationHistoryBuilder;
use App\Ai\History\ResumedTurn;
use App\Ai\History\ToolRounds;
use App\Ai\Multimodal\UserMessageComposer;
use App\Ai\Streaming\AssistantStreamer;
use App\Ai\Streaming\RunningTurnStore;
use App\Ai\Streaming\StreamedAssistantResult;
use App\Ai\Streaming\TurnStepCollector;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ConfiguredTiers;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\UsageSource;
use App\Memory\WorkingMemoryRefresher;
use App\Mercure\ConversationEventPublisher;
use App\Mercure\UserEventPublisher;
use App\Message\GenerateConversationTitle;
use App\Message\UserMessage;
use App\Quota\TokenQuotaManager;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\MessageAttachmentRepository;
use App\Schedule\ScheduledRunScope;
use App\Schedule\ScheduledTaskRunResult;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\UserMessage as AiUserMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

readonly class ConversationRunner
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ConversationRepository $conversationRepository,
        private ChatMessageRepository $chatMessageRepository,
        private WorkingMemoryRefresher $workingMemoryRefresher,
        private MessageBusInterface $messageBus,
        private ConversationContext $conversationContext,
        private LoggerInterface $logger,
        private ConversationEventPublisher $streamPublisher,
        private TokenQuotaManager $tokenQuotaManager,
        private ConversationHistoryBuilder $historyBuilder,
        private ConversationErrorRecorder $errorRecorder,
        private AssistantStreamer $streamer,
        private ConfiguredTiers $configuredTiers,
        private UserEventPublisher $userEvents,
        private UserMessageComposer $messageComposer,
        private MessageAttachmentRepository $attachmentRepository,
        private SubagentScope $subagentScope,
        private TranslatorInterface $translator,
        private RunningTurnStore $runningTurns,
        private EventDispatcherInterface $eventDispatcher,
        private ScheduledRunScope $runScope,
        private ApprovalResumption $approvalResumption,
        private ApprovedCallRunner $approvedCallRunner,
    ) {
    }

    public function run(UserMessage $message, ?User $owner = null): void
    {
        $conversation = $this->conversationRepository->find($message->conversationId);

        if (null === $conversation) {
            // deleted between dispatch and handling
            $this->logger->warning('UserMessage for an unknown conversation; ignored.', [
                'conversation_id' => $message->conversationId,
            ]);

            return;
        }

        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        $convOwner = $conversation->getOwner();
        $userId = $convOwner?->getId() ?? $owner?->getId();
        \assert(null !== $userId);

        if (null !== $convOwner && $convOwner->getId() !== $owner?->getId()) {
            $this->logger->warning('Ownership mismatch on conversation; message ignored.', [
                'conversation_id' => $conversationId,
                'expected_owner_id' => $convOwner->getId(),
                'actual_owner_id' => $owner?->getId(),
            ]);
            $this->streamPublisher->publishError($userId, $conversationId, 'Access denied to this conversation.');

            return;
        }

        // the sidebar shows the conversation as busy for as long as the turn lasts, whatever its outcome
        $this->userEvents->conversationTurn($conversation, true);
        // what a turn interrupted by a dead worker left behind must not be shown as this one's
        $this->runningTurns->forget($conversationId);

        $assistantMessageId = null;
        try {
            $assistantMessageId = $this->runTurn($message, $owner, $conversation, $conversationId, $userId, $convOwner);
        } finally {
            $this->runningTurns->forget($conversationId);
            $this->userEvents->conversationTurn($conversation, false);
            $this->turnEnded($conversationId, $assistantMessageId);
        }
    }

    // a listener relays the outcome elsewhere: its failure must not fail a turn that is already flushed
    private function turnEnded(int $conversationId, ?int $assistantMessageId): void
    {
        try {
            $this->eventDispatcher->dispatch(new ConversationTurnEnded($conversationId, $assistantMessageId));
        } catch (\Throwable $e) {
            $this->logger->error('A listener of the end of a turn failed.', [
                'exception' => $e,
                'conversation_id' => $conversationId,
            ]);
        }
    }

    // the files of the user's row ride along; a message queued without its row (or a foreign one) is just its text
    private function currentUserMessage(UserMessage $message, Conversation $conversation, bool $vision): AiUserMessage
    {
        $row = null === $message->chatMessageId ? null : $this->chatMessageRepository->find($message->chatMessageId);
        if (null === $row || $row->getConversation() !== $conversation) {
            if (null !== $message->chatMessageId) {
                $this->logger->warning('The user message row of a queued turn is missing or belongs to another conversation; using its text only.', [
                    'conversation_id' => $conversation->getId(),
                    'chat_message_id' => $message->chatMessageId,
                ]);
            }

            return Message::ofUser($message->content);
        }

        return $this->messageComposer->compose($row, $this->attachmentRepository->findByMessages([$row])[$row->getId() ?? 0] ?? [], $vision);
    }

    /**
     * @return list<array{tool: string, detail: string|null, started_at: string, ended_at: string|null, ok: bool|null, sources?: list<array{type: string, id: int}>, media?: list<array{id: string, kind: string, filename?: string, size?: int}>}> the steps of the answer that waited; the step of an approved call is left out, it is the one that now runs
     */
    private static function earlierSteps(ResumedTurn $resumed): array
    {
        $earlier = $resumed->row->getSteps() ?? [];
        if (null !== $resumed->approvedCall) {
            foreach (array_reverse(array_keys($earlier)) as $index) {
                if ($earlier[$index]['tool'] === $resumed->approvedCall->getName()) {
                    unset($earlier[$index]);
                    break;
                }
            }
        }

        return array_values($earlier);
    }

    private function runTurn(UserMessage $message, ?User $owner, Conversation $conversation, int $conversationId, int $userId, ?User $convOwner): ?int
    {
        // includes errors: the DOM stream id must be unique per turn
        $priorMessageCount = $this->chatMessageRepository->count(['conversation' => $conversation]);
        // count only non-error assistant rows so a failed first attempt still counts as first exchange
        $isFirstExchange = 0 === $this->chatMessageRepository->countNonErrorAssistant($conversation);

        $streamId = $conversationId.'-'.$priorMessageCount;

        $this->conversationContext->set($conversation);

        $tier = $this->configuredTiers->resolveFor($conversation);

        // moved to a model with a smaller budget since its last turn: folded before it is sent, not after
        if ($this->workingMemoryRefresher->exceedsBudget($conversation)) {
            $this->compact($conversation, $userId, $conversationId);
        }

        // decided on an approval: the turn that waited goes on, instead of starting over under its own leftovers
        $resumed = null === $message->resumedApprovalId || null === $message->chatMessageId
            ? null
            : $this->approvalResumption->prepare($conversation, $message->chatMessageId, $message->resumedApprovalId);

        $history = $this->historyBuilder->buildWindow($conversation, $resumed?->row);
        $messages = new MessageBag(...$history, ...[$this->currentUserMessage($message, $conversation, $tier->vision)], ...($resumed->messages ?? []));

        $owningUser = $convOwner ?? $owner;

        if (null !== $owningUser && null !== $this->quotaError($conversation, $owningUser, $userId, $conversationId, $streamId)) {
            return null;
        }

        // what the first half of the turn showed (its calls, a generated image) stays under the answer:
        // the bubble that waited goes on as this stream's, instead of a second one opening under it
        $earlierSteps = null === $resumed ? [] : self::earlierSteps($resumed);
        if (null !== $resumed && null !== ($waitingId = $resumed->row->getId())) {
            $this->runningTurns->save($conversationId, $streamId, $earlierSteps, $waitingId);
            $this->streamPublisher->resumeAssistantStream($userId, $conversationId, $streamId, $waitingId, $earlierSteps);
        }

        // inside the stream, once its steps are open: the approved call shows like any call of the turn
        $approvedResult = null;
        $streamResult = $this->streamer->stream($conversation, $userId, $messages, $streamId, null === $resumed?->approvedCall ? null : function () use ($resumed, $messages, &$approvedResult): void {
            $approvedResult = $this->approvedCallRunner->run($resumed, $messages);
        }, $earlierSteps);

        if (null === $streamResult) {
            // error already persisted + published inside the streamer
            if (null !== $resumed && null !== $approvedResult && $this->entityManager->isOpen()) {
                $this->approvalResumption->keepResult($resumed, $approvedResult);
                $this->entityManager->flush();
            }

            return null;
        }

        $assistantMessage = $this->persistAssistantResponse($conversation, $streamResult);
        if (null === $assistantMessage && null !== $resumed && null !== $approvedResult) {
            $this->approvalResumption->keepResult($resumed, $approvedResult);
        }

        // the answer that goes on holds the whole turn, the waiting one included: one row, not two.
        // A turn that left nothing keeps the waiting row, so that the next attempt finds the same state.
        if (null !== $resumed && null !== $assistantMessage) {
            $assistantMessage->setToolRounds(ToolRounds::encode($streamResult->toolRounds, [...$resumed->sources, ...$streamResult->toolSources]));
            $this->entityManager->remove($resumed->row);
        }

        // a tool-only turn persists no row and shows the user nothing: not activity. The flush
        // still has to happen — SkillUnlockListener may have left $unlockedSkills dirty.
        $unarchived = null !== $assistantMessage && $conversation->markActivity($assistantMessage->getCreatedAt());
        $conversation->setContextTokens($streamResult->contextTokens > 0 ? $streamResult->contextTokens : null);
        $this->conversationRepository->flushLocked($conversationId);
        if ($unarchived) {
            $this->userEvents->conversationUpdated($conversation);
        }

        if (null !== $owningUser) {
            $this->tokenQuotaManager->recordUsage($owningUser, $streamResult->promptTokens, $streamResult->completionTokens, $tier, UsageSource::CHAT, $streamResult->cachedTokens);
        }

        // fired last, after markActivity()'s flush: gives the client a frame it can point to as
        // proof the activity it owes a read mark for has actually landed, instead of the 1s
        // debounce racing the flush above
        if (null !== $assistantMessage) {
            $this->streamPublisher->publishTurnComplete($userId, $conversationId);
        }

        // swallow errors: a compaction failure must not fail an already-flushed turn (redelivery would double the response)
        //
        // compactIfNeeded() only touches $summary/$summarizedUntilId, never $lastActivityAt: a
        // fold is invisible to the user, so it must not mark the conversation unread — which it
        // used to, the moment this ran (an LLM call, so seconds after the last Mercure frame) with
        // nothing published behind it for the client to re-mark the conversation read against.
        $this->compact($conversation, $userId, $conversationId);

        if ($isFirstExchange && !$conversation->isTemporary()) {
            $this->messageBus->dispatch(new GenerateConversationTitle($conversationId));
        }

        return $assistantMessage?->getId();
    }

    public function runScheduledTask(Conversation $channel, string $taskTitle, string $taskPrompt, ?User $owner): ScheduledTaskRunResult
    {
        $channelId = $channel->getId();
        \assert(null !== $channelId);

        $channelOwner = $channel->getOwner() ?? $owner;
        $userId = $channelOwner?->getId();
        \assert(null !== $channelOwner && null !== $userId);

        $this->userEvents->conversationTurn($channel, true);
        $this->runningTurns->forget($channelId);

        $result = null;
        try {
            return $result = $this->runScheduledTurn($channel, $channelOwner, $userId, $channelId, $taskTitle, $taskPrompt);
        } finally {
            $this->runningTurns->forget($channelId);
            $this->userEvents->conversationTurn($channel, false);
            $this->turnEnded($channelId, $result?->assistantMessageId);
        }
    }

    private function runScheduledTurn(Conversation $channel, User $channelOwner, int $userId, int $channelId, string $taskTitle, string $taskPrompt): ScheduledTaskRunResult
    {
        $this->conversationContext->set($channel);

        $messageCount = $this->chatMessageRepository->count(['conversation' => $channel]);
        $streamId = $channelId.'-'.$messageCount;

        $this->streamPublisher->publishTyping($userId, $channelId);

        // $channelOwner guaranteed non-null (see assert above)
        $quotaError = $this->quotaError($channel, $channelOwner, $userId, $channelId, $streamId);
        if (null !== $quotaError) {
            return new ScheduledTaskRunResult(false, $quotaError, null);
        }

        // stateless: only the task prompt, no channel history
        $messages = new MessageBag(Message::ofUser($taskPrompt));

        $streamResult = $this->streamer->stream($channel, $userId, $messages, $streamId);

        if (null === $streamResult) {
            // error already persisted + published inside the streamer
            return new ScheduledTaskRunResult(false, 'The agent failed to complete the task. See the Scheduled tasks channel for details.', null);
        }

        $accumulatedText = $streamResult->text;

        // a model that "writes nothing" may still emit a zero-width space: that is no answer
        $blank = 1 === preg_match('/^[\s\x{200B}-\x{200D}\x{2060}\x{FEFF}]*$/u', $accumulatedText);

        // staying silent was the model's last act: whatever it writes after is a closing remark (models cannot
        // help adding one), not a result. A silence followed by more work is ambiguous, and then the text wins
        if (($blank || $streamResult->endedWithTool('task_stay_silent')) && null !== ($silence = $this->runScope->silentReason())) {
            // the model looked and said there is nothing to report: no bubble (an hourly channel does not
            // fill with "nothing to report"), but the tokens were spent and the turn is over
            $this->tokenQuotaManager->recordUsage($channelOwner, $streamResult->promptTokens, $streamResult->completionTokens, $this->configuredTiers->resolveFor($channel), UsageSource::SCHEDULED, $streamResult->cachedTokens);
            $this->streamPublisher->publishTurnComplete($userId, $channelId);

            return ScheduledTaskRunResult::silent($silence, $streamResult->steps);
        }

        if ($blank) {
            // the model gathered its reports and wrote nothing, even when asked again: the reports are the deliverable
            $digest = $this->delegatedDigest($channelOwner);
            if ('' === $digest) {
                return $this->scheduledTaskFailure($channel, $channelOwner, $userId, $channelId, $streamId, $taskTitle, $streamResult);
            }

            $this->logger->warning('A scheduled turn wrote no answer; delivering the delegated reports.', [
                'conversation_id' => $channelId,
                'owner_id' => $userId,
                'model_tier' => $streamResult->tierName,
                'reports' => \count($this->subagentScope->reports()),
            ]);

            $streamResult = $streamResult->withText($digest);
            $accumulatedText = $digest;

            // the streamer closed the bubble for lack of text
            $this->streamPublisher->startAssistantStream($userId, $channelId, $streamId, $digest, null, $streamResult->hasReasoning(), $streamResult->tierName, $streamResult->reasoningMode);
            $this->streamPublisher->updateAssistantStream($userId, $channelId, $streamId, $digest, true, null, $streamResult->sources, $streamResult->hasReasoning(), null, $streamResult->steps);
        }

        $assistantMessage = $this->persistAssistantResponse($channel, $streamResult);
        \assert(null !== $assistantMessage);

        $unarchived = $channel->markActivity($assistantMessage->getCreatedAt());
        $this->entityManager->flush();
        if ($unarchived) {
            $this->userEvents->conversationUpdated($channel);
        }

        // same race closed as in run(): a client with the channel open must see this frame before
        // it can mark the just-written activity read
        $this->streamPublisher->publishTurnComplete($userId, $channelId);

        $this->tokenQuotaManager->recordUsage($channelOwner, $streamResult->promptTokens, $streamResult->completionTokens, $this->configuredTiers->resolveFor($channel), UsageSource::SCHEDULED, $streamResult->cachedTokens);

        return new ScheduledTaskRunResult(true, null, $accumulatedText, $assistantMessage->getId());
    }

    private function compact(Conversation $conversation, int $userId, int $conversationId): void
    {
        try {
            $folded = $this->workingMemoryRefresher->compactIfNeeded($conversation);
            if ($folded > 0) {
                $this->entityManager->flush();
                $this->streamPublisher->publishCompacted($userId, $conversationId, $folded);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Working-memory compaction failed; skipping.', [
                'exception' => $e,
                'conversation_id' => $conversationId,
            ]);
        }
    }

    private function delegatedDigest(User $owner): string
    {
        $reports = $this->subagentScope->reports();
        if ([] === $reports) {
            return '';
        }

        $intro = $this->translator->trans('scheduled_task.digest_intro', [], null, $owner->getLocale());

        return $intro."\n\n".implode("\n\n---\n\n", $reports);
    }

    /**
     * A scheduled turn with no visible answer is a failure, not a silent success:
     * the final text is the only thing the user ever sees, so a "✓ executed" line there would
     * hide a task that is quietly broken. Mirrors quotaError()'s shape — record, publish, report.
     */
    private function scheduledTaskFailure(Conversation $channel, User $owner, int $userId, int $channelId, string $streamId, string $taskTitle, StreamedAssistantResult $streamResult): ScheduledTaskRunResult
    {
        // an error, not a warning: a task that silently stops delivering must reach Sentry, and the
        // tools it called are the only trace of where the turn stopped (no row is persisted for it)
        $calls = TurnStepCollector::toolCalls($streamResult->steps);
        $this->logger->error('A scheduled turn ended without a visible answer.', [
            'conversation_id' => $channelId,
            'owner_id' => $userId,
            'model_tier' => $streamResult->tierName,
            'finish_reason' => $streamResult->finishReason,
            'has_reasoning' => $streamResult->hasReasoning(),
            'tool_calls' => \count($calls),
            'tools' => array_column($calls, 'tool'),
            'failed_tools' => \count(array_filter($calls, static fn (array $step): bool => false === $step['ok'])),
            'preamble_count' => \count($streamResult->preambles),
            'prompt_tokens' => $streamResult->promptTokens,
            'completion_tokens' => $streamResult->completionTokens,
            'duration_ms' => $streamResult->durationMs,
        ]);

        $failure = match (true) {
            $streamResult->hasReasoning() && 'length' === $streamResult->finishReason => \sprintf('Task "%s" produced no answer: the model spent its entire output budget on internal reasoning. Increase advanced.max_output_tokens or pick a lighter reasoning mode for this task.', $taskTitle),
            $streamResult->hasReasoning() => \sprintf('Task "%s" produced only internal reasoning and no final answer. Try again, or pick a lighter reasoning mode for this task.', $taskTitle),
            default => \sprintf('Task "%s" ended without producing a final answer.', $taskTitle),
        };

        // keeps the reasoning trace for debugging (a no-op when the turn produced none);
        // record() flushes both rows
        $this->persistAssistantResponse($channel, $streamResult);
        $this->errorRecorder->record($channel, $failure);

        // the tokens were spent whatever the outcome
        $this->tokenQuotaManager->recordUsage($owner, $streamResult->promptTokens, $streamResult->completionTokens, $this->configuredTiers->resolveFor($channel), UsageSource::SCHEDULED, $streamResult->cachedTokens);

        $this->streamPublisher->publishError($userId, $channelId, $failure, $streamId, false);

        return new ScheduledTaskRunResult(false, $failure, null);
    }

    /**
     * Persists the assistant row, not flushed: the caller flushes once. Null when the turn
     * produced neither text nor a reasoning trace worth keeping.
     */
    private function persistAssistantResponse(Conversation $conversation, StreamedAssistantResult $result): ?ChatMessage
    {
        if ('' === $result->text && !$result->hasReasoning()) {
            return null;
        }

        $message = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(Role::Assistant->value)
            ->setContent($result->text)
            ->setReasoning($result->hasReasoning() ? $result->reasoning : null)
            ->setSources($result->hasSources() ? $result->sources : null)
            ->setSteps([] !== $result->steps ? $result->steps : null)
            // a scheduled channel never replays them (ToolRoundReplayPolicy): not worth months of rows
            ->setToolRounds($conversation->isScheduled() ? null : ToolRounds::encode($result->toolRounds, $result->toolSources))
            ->setDurationMs($result->durationMs)
            ->setModel($result->tierName)
            ->setReasoningMode($result->reasoningMode);
        $this->entityManager->persist($message);

        return $message;
    }

    /**
     * @return string|null the user-facing message when the owner's monthly quota is exhausted
     *                     (already recorded + published), null when the turn may proceed
     */
    private function quotaError(Conversation $conversation, User $owner, int $userId, int $conversationId, string $streamId): ?string
    {
        if (!$this->tokenQuotaManager->isExhausted($owner)) {
            return null;
        }

        $this->logger->info('Turn refused: the monthly token quota is exhausted.', ['conversation_id' => $conversationId, 'owner_id' => $userId]);

        $message = \sprintf(
            'You have reached your monthly token quota. It will reset on %s. Please try again then.',
            $this->tokenQuotaManager->getResetDate()->format('F j, Y'),
        );

        $this->errorRecorder->record($conversation, $message);
        $this->streamPublisher->publishError($userId, $conversationId, $message, $streamId, false);

        return $message;
    }
}
