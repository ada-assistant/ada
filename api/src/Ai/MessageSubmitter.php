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

use App\Ai\Tier\ConfiguredTiers;
use App\Artifact\ManualEditNote;
use App\Attachment\AttachmentException;
use App\Attachment\AttachmentStorage;
use App\Attachment\PreparedAttachment;
use App\Entity\ChannelThread;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\MessageAttachment;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Mercure\ConversationEventPublisher;
use App\Mercure\UserEventPublisher;
use App\Message\UserMessage;
use App\Messenger\ChatTurnRouter;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Schedule\TaskRunQuote;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final readonly class MessageSubmitter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private ConversationEventPublisher $streamPublisher,
        private ConversationRepository $conversationRepository,
        private ChatMessageRepository $chatMessageRepository,
        private AttachmentStorage $attachmentStorage,
        private LoggerInterface $logger,
        private UserEventPublisher $userEvents,
        private ManualEditNote $manualEdits,
        private ConfiguredTiers $tiers,
        private ChatTurnRouter $turnRouter,
    ) {
    }

    /**
     * @param list<PreparedAttachment> $attachments
     */
    public function startConversation(string $content, ?User $owner, ?string $tier = null, ?Project $project = null, ?string $reasoning = null, ?CliOrigin $cli = null, array $attachments = [], bool $temporary = false, bool $interview = false, ?ChannelOrigin $channel = null, ?TaskRunQuote $quote = null): Conversation
    {
        // what a temporary conversation leaves behind must not point at a task's run
        if ($quote instanceof TaskRunQuote && ($temporary || $interview || $cli instanceof CliOrigin || $channel instanceof ChannelOrigin)) {
            throw new \LogicException('A task result can only be quoted in an ordinary web conversation.');
        }

        // a messaging app conversation is an ordinary one held elsewhere: listed, remembered (when direct), never a terminal's
        if ($channel instanceof ChannelOrigin && ($temporary || $interview || $cli instanceof CliOrigin || $project instanceof Project)) {
            throw new \LogicException('A messaging app conversation cannot be temporary, an interview, a CLI one or part of a project.');
        }

        // an interview feeds the long-term memory, which neither a temporary conversation nor the CLI has
        if ($interview && ($temporary || $cli instanceof CliOrigin)) {
            throw new \LogicException('An interview cannot be temporary or run from the CLI.');
        }

        $conversation = new Conversation();
        // set before the flush and the dispatch: the worker may pick the message up at once, and a
        // turn that starts without its device would run without the CLI's tools
        if ($cli instanceof CliOrigin) {
            $conversation->setSurface(ConversationSurface::CLI);
            $conversation->setDevice($cli->device);
            $conversation->setDeviceSession($cli->session);
            $conversation->setAgentDefinition($cli->prompt, $cli->context);
            $conversation->setWorkspaceKey($cli->workspaceKey);
        }
        if ($channel instanceof ChannelOrigin) {
            $conversation->setSurface($channel->surface);
            $conversation->setChannel($channel->channel);
        }
        $conversation->setTemporary($temporary);
        $conversation->setInterview($interview);
        $conversation->setModel($tier);
        $conversation->setReasoning($reasoning);
        // shown until GenerateConversationTitleHandler replaces it — avoids a blank "New
        // conversation" title for the whole first turn plus LLM latency. A temporary conversation
        // is listed nowhere, so it keeps none: its first message is not copied into a second column
        $provisionalTitle = $temporary ? null : ConversationTitle::fromMessage($content);
        if ($quote instanceof TaskRunQuote) {
            // the question is the stored message's head; the quote is appended once the title is guessed from it
            $conversation->setSourceTaskRun($quote->run);
            $content = $quote->appendTo($content);
        }
        if (null !== $provisionalTitle) {
            $conversation->setTitle($provisionalTitle);
            $conversation->setTitlePending(true);
        }
        if ($owner instanceof User) {
            $conversation->setOwner($owner);
            // the CLI owns its prompt, and the other people of a shared thread are not the ones who wrote them
            if (!$cli instanceof CliOrigin && !$conversation->isShared()) {
                $conversation->setUserInstructions($owner->getInstructions());
            }
        }
        if ($project instanceof Project) {
            $conversation->setProject($project);
        }
        $this->entityManager->persist($conversation);

        $userMessage = (new ChatMessage())
            ->setConversation($conversation)
            ->setRole(Role::User->value)
            ->setContent($content)
            ->setAuthorName($channel?->authorName);
        $conversation->markActivity($userMessage->getCreatedAt());
        $this->entityManager->persist($userMessage);
        // in the same flush as the conversation: a turn that ends before its thread exists has nowhere to answer
        if ($channel instanceof ChannelOrigin) {
            $this->entityManager->persist((new ChannelThread($conversation, $channel->channel, $channel->threadKey, $channel->generation))->setPlaceholderRef($channel->placeholderRef)->setLastContextRef($channel->contextRef)->beginTurn());
        }
        $stored = $this->storeAttachments($userMessage, $owner, $attachments);
        // flush before dispatch so the message survives a later AI error
        $this->flushOrDiscard($stored);

        // the owner is presumed to already be looking at a conversation they just started;
        // persistReadMark() bypasses the ORM flush cycle on purpose — see its docblock
        $conversation->markRead();
        $this->conversationRepository->persistReadMark($conversation);

        $conversationId = $conversation->getId() ?? throw new \LogicException('Conversation has no ID after flush.');
        $ownerId = $owner?->getId();

        $this->dispatchTurn('start', $content, $conversationId, $ownerId, $userMessage->getId());

        return $conversation;
    }

    /**
     * @param list<PreparedAttachment> $attachments
     */
    public function appendMessage(int $conversationId, string $content, ?int $ownerId, string $tier, ?string $reasoning = null, array $attachments = [], ?string $authorName = null): void
    {
        /** @var Conversation $conversationRef */
        $conversationRef = $this->entityManager->getReference(Conversation::class, $conversationId);
        $conversationRef->setModel($tier);
        $conversationRef->setReasoning($reasoning);

        $userMessage = (new ChatMessage())
            ->setConversation($conversationRef)
            ->setRole(Role::User->value)
            ->setContent($content)
            ->setAuthorName($authorName)
            ->setModelNote($this->manualEdits->take($conversationId, $this->tiers->resolveFor($conversationRef)->privacy->readable()));
        $unarchived = $conversationRef->markActivity($userMessage->getCreatedAt());
        $this->entityManager->persist($userMessage);
        $owner = null === $ownerId || [] === $attachments ? null : $this->entityManager->getReference(User::class, $ownerId);
        $stored = $this->storeAttachments($userMessage, $owner, $attachments);
        $this->flushOrDiscard($stored, $conversationId);
        if ($unarchived) {
            $this->userEvents->conversationUpdated($conversationRef);
        }

        // markActivity() above just pushed lastActivityAt past lastReadAt; the sender is by
        // definition looking at the conversation, so re-arm the watermark instead of flagging it unread
        $conversationRef->markRead();
        $this->conversationRepository->persistReadMark($conversationRef);

        $userMessageId = $userMessage->getId();

        if (null !== $ownerId) {
            $this->streamPublisher->publishUserMessage($ownerId, $conversationId, $content, $userMessageId, $userMessage->getCreatedAt(), $stored, $userMessage->getAuthorName());
            $this->streamPublisher->publishTyping($ownerId, $conversationId);
        }

        $this->dispatchTurn('append', $content, $conversationId, $ownerId, $userMessageId);
    }

    /**
     * @return bool false when there is no user message to re-dispatch
     */
    public function resubmitLastUserMessage(int $conversationId, ?int $ownerId, ?int $decidedApprovalId = null): bool
    {
        $conversation = $this->conversationRepository->find($conversationId);
        if (null === $conversation) {
            return $this->nothingTo('resubmit', 'conversation_not_found', $conversationId);
        }

        $lastUser = $this->chatMessageRepository->findLastUserMessage($conversation);
        if (null === $lastUser) {
            return $this->nothingTo('resubmit', 'no_user_message', $conversationId);
        }

        $this->dispatchTurn('resubmit', $lastUser->getContent() ?? '', $conversationId, $ownerId, $lastUser->getId(), $decidedApprovalId);

        if (null !== $ownerId) {
            $this->streamPublisher->publishTyping($ownerId, $conversationId);
        }

        return true;
    }

    /**
     * Rewrites the last user message in place and re-runs the turn.
     *
     * The row is edited rather than deleted and recreated: its id stays valid, so the memory
     * watermarks, the DOM anchors and findResponsesAfter() all keep pointing at the right thing.
     *
     * @return bool false when the conversation has no user message to replace
     */
    public function replaceLastUserMessage(int $conversationId, ?int $ownerId, string $content): bool
    {
        $conversation = $this->conversationRepository->find($conversationId);
        if (null === $conversation) {
            return $this->nothingTo('replace', 'conversation_not_found', $conversationId);
        }

        $lastUser = $this->chatMessageRepository->findLastUserMessage($conversation);
        $lastUserId = $lastUser?->getId();
        if (null === $lastUser || null === $lastUserId) {
            return $this->nothingTo('replace', 'no_user_message', $conversationId);
        }

        $this->deleteResponsesAfter($conversation, $lastUserId);
        $this->rewindMemoryWatermarks($conversation, $lastUserId);

        // a question about a task's result stays about it when it is reworded
        $content = TaskRunQuote::keepQuote((string) $lastUser->getContent(), $content);
        $lastUser->setContent($content);
        $unarchived = $conversation->markActivity();
        $this->entityManager->flush();
        if ($unarchived) {
            $this->userEvents->conversationUpdated($conversation);
        }

        // markActivity() just pushed lastActivityAt past lastReadAt, and the person editing is
        // looking right at the conversation — without this it lights up its own unread dot
        $conversation->markRead();
        $this->conversationRepository->persistReadMark($conversation);

        $this->dispatchTurn('replace', $content, $conversationId, $ownerId, $lastUserId);

        if (null !== $ownerId) {
            $this->streamPublisher->publishTyping($ownerId, $conversationId);
        }

        return true;
    }

    /**
     * Pulls both memory watermarks back below an edited message.
     *
     * summarizedUntilId matters most: past it, buildWindow() replays nothing, so the model would
     * keep reading the pre-edit text out of Conversation::$summary and never see the correction.
     * consolidatedUntilId is the same shape one level up — the nightly pass already mined the old
     * wording into a souvenir, and only a rewind makes it read the turn again.
     *
     * Rewinding duplicates context (the rows are replayed *and* still summarised) rather than
     * losing any, and the next fold collapses it again. Deliberately written through the entity:
     * persistConsolidationMark() exists to preserve updatedAt, which is the opposite of what a new
     * turn wants.
     */
    private function rewindMemoryWatermarks(Conversation $conversation, int $lastUserId): void
    {
        $summarized = $conversation->getSummarizedUntilId();
        $consolidated = $conversation->getConsolidatedUntilId();

        if ((null === $summarized || $summarized < $lastUserId)
            && (null === $consolidated || $consolidated < $lastUserId)
        ) {
            return;
        }

        $previousId = $this->chatMessageRepository->findLastIdBefore($conversation, $lastUserId);

        if (null !== $summarized && $summarized >= $lastUserId) {
            $conversation->setSummarizedUntilId($previousId);
        }

        if (null !== $consolidated && $consolidated >= $lastUserId) {
            $conversation->setConsolidatedUntilId($previousId);
        }
    }

    private function deleteResponsesAfter(Conversation $conversation, int $afterId): void
    {
        foreach ($this->chatMessageRepository->findResponsesAfter($conversation, $afterId) as $response) {
            $this->entityManager->remove($response);
        }
    }

    /**
     * @param string|null $tier when given (the error bubble's "retry with another model" menu),
     *                          switches the conversation to it before replaying
     *
     * @return bool false when there is nothing to regenerate (no user message, or the last
     *              assistant turn has not been produced yet)
     */
    public function regenerateLastResponse(int $conversationId, ?int $ownerId, ?string $tier = null): bool
    {
        $conversation = $this->conversationRepository->find($conversationId);
        if (null === $conversation) {
            return $this->nothingTo('regenerate', 'conversation_not_found', $conversationId);
        }

        $lastUser = $this->chatMessageRepository->findLastUserMessage($conversation);
        if (null === $lastUser) {
            return $this->nothingTo('regenerate', 'no_user_message', $conversationId);
        }

        $lastUserId = $lastUser->getId();
        if (null === $lastUserId) {
            return $this->nothingTo('regenerate', 'no_user_message_id', $conversationId);
        }

        if ([] === $this->chatMessageRepository->findResponsesAfter($conversation, $lastUserId)) {
            return $this->nothingTo('regenerate', 'no_response_to_replace', $conversationId);
        }

        if (null !== $tier) {
            $conversation->setModel($tier);
        }

        $this->deleteResponsesAfter($conversation, $lastUserId);
        $this->entityManager->flush();

        $this->dispatchTurn('regenerate', $lastUser->getContent() ?? '', $conversationId, $ownerId, $lastUserId);

        if (null !== $ownerId) {
            $this->streamPublisher->publishTyping($ownerId, $conversationId);
        }

        return true;
    }

    private function dispatchTurn(string $origin, string $content, int $conversationId, ?int $ownerId, ?int $userMessageId, ?int $resumedApprovalId = null): void
    {
        // already loaded by every caller: the identity map answers
        $transport = $this->turnRouter->transportFor($this->conversationRepository->find($conversationId));
        $this->messageBus->dispatch(new UserMessage($content, $conversationId, $ownerId, $userMessageId, $resumedApprovalId), [new TransportNamesStamp([$transport])]);

        $this->logger->info('Chat turn dispatched to the worker.', [
            'origin' => $origin,
            'transport' => $transport,
            'conversation_id' => $conversationId,
            'owner_id' => $ownerId,
            'chat_message_id' => $userMessageId,
        ]);
    }

    // a replay that finds nothing to replay is a stale client or a race: worth a trace, never an error
    private function nothingTo(string $operation, string $reason, int $conversationId): false
    {
        $this->logger->warning('A conversation action found nothing to work on.', [
            'operation' => $operation,
            'reason' => $reason,
            'conversation_id' => $conversationId,
        ]);

        return false;
    }

    /**
     * Writes the files, then persists their rows: a failed write leaves nothing behind. The caller flushes.
     *
     * @param list<PreparedAttachment> $attachments
     *
     * @return list<MessageAttachment>
     */
    private function storeAttachments(ChatMessage $message, ?User $owner, array $attachments): array
    {
        if ([] === $attachments) {
            return [];
        }
        if (!$owner instanceof User) {
            throw new \LogicException('An attachment needs an owner.');
        }

        $stored = [];
        try {
            foreach ($attachments as $prepared) {
                $attachment = (new MessageAttachment($owner, $message, $prepared->kind, $prepared->mime, $prepared->size, $prepared->filename))
                    ->setExtraction($prepared->text, $prepared->truncated);
                $this->attachmentStorage->write($attachment, $prepared->file->getPathname());
                $stored[] = $attachment;
            }
        } catch (\Throwable $e) {
            $this->discard($stored);

            // a warning, not an error: the 500 below carries the same exception to Sentry
            $this->logger->warning('Storing a message attachment failed; the files written so far were discarded.', [
                'owner_id' => $owner->getId(),
                'attachments' => \count($attachments),
                'exception' => $e,
            ]);

            throw new AttachmentException('attachment.error.store_failed', 500, previous: $e);
        }

        foreach ($stored as $attachment) {
            $message->getAttachments()->add($attachment);
            $this->entityManager->persist($attachment);
        }

        return $stored;
    }

    /**
     * @param list<MessageAttachment> $stored
     */
    private function flushOrDiscard(array $stored, ?int $lockedConversationId = null): void
    {
        try {
            if (null !== $lockedConversationId) {
                $this->conversationRepository->flushLocked($lockedConversationId);
            } else {
                $this->entityManager->flush();
            }
        } catch (\Throwable $e) {
            $this->discard($stored);

            throw $e;
        }
    }

    /**
     * @param list<MessageAttachment> $stored
     */
    private function discard(array $stored): void
    {
        foreach ($stored as $attachment) {
            $this->attachmentStorage->delete($attachment);
        }
    }
}
