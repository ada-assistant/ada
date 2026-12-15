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

namespace App\MessageHandler;

use App\Channel\ApprovalButtonToken;
use App\Channel\ApprovalView;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelMarkdownRenderer;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelRegistry;
use App\Channel\ExternalUser;
use App\Channel\RenderedReply;
use App\Entity\ChannelMessageRef;
use App\Entity\ChannelThread;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\ToolApprovalRequest;
use App\Message\ChannelApprovalAnswered;
use App\Message\ChannelApprovalAsked;
use App\Message\ChannelPrivateNotice;
use App\Message\ChannelReplyProgress;
use App\Message\ChannelTurnOutcome;
use App\Repository\ChannelMessageRefRepository;
use App\Repository\ChannelThreadRepository;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\ToolApprovalRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Says in a messaging app what happened in its conversation: the answer of a turn, the question
 * of a tool approval, its outcome. The only place a platform is written to, on the `channels`
 * transport and its single consumer.
 */
final readonly class ChannelOutboundHandler
{
    private const int PROGRESS_MAX_AGE_SECONDS = 10;

    public function __construct(
        private ChannelRegistry $registry,
        private ConversationRepository $conversations,
        private ChannelThreadRepository $threads,
        private ChatMessageRepository $messages,
        private ToolApprovalRequestRepository $approvals,
        private ChannelMessageRefRepository $refs,
        private ChannelMarkdownRenderer $renderer,
        private ApprovalButtonToken $tokens,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler]
    public function turnOutcome(ChannelTurnOutcome $message): void
    {
        $conversation = $this->conversations->find($message->conversationId);
        [$thread, $adapter] = $this->destination($conversation);
        if (null === $conversation || null === $thread || null === $adapter) {
            return;
        }

        $locale = $conversation->getOwner()?->getLocale();
        $reply = $this->replyOf($conversation, $message->assistantMessageId, $adapter, $locale);

        try {
            $adapter->finishReply($thread->ref(), $thread->getPlaceholderRef(), $reply);
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return;
        }

        $thread->setPlaceholderRef(null)->endTurn();
        $this->entityManager->flush();

        // answered where the owner reads it: the web app has nothing new to flag
        $conversation->markRead();
        $this->conversations->persistReadMark($conversation);
    }

    /**
     * Best effort: a step that cannot be shown is skipped, the answer itself comes with the end of
     * the turn. One that waited in the queue is dropped rather than shown late, over a newer one.
     */
    #[AsMessageHandler]
    public function progress(ChannelReplyProgress $message): void
    {
        if ($this->clock->now()->getTimestamp() - $message->sentAt > self::PROGRESS_MAX_AGE_SECONDS) {
            return;
        }

        $conversation = $this->conversations->find($message->conversationId);
        [$thread, $adapter] = $this->destination($conversation);
        $handle = $thread?->getPlaceholderRef();
        if (null === $conversation || null === $thread || null === $adapter || null === $handle || !$thread->isTurnRunning()) {
            return;
        }

        $text = '' !== trim($message->text)
            ? $message->text.' …'
            : '_'.$this->translator->trans('channel.reply.working', ['tool' => (string) $message->toolLabel], null, $conversation->getOwner()?->getLocale()).'_';

        try {
            $adapter->updateReply($thread->ref(), $handle, $this->renderer->render($text, [], $adapter->capabilities())->chunks[0]);
        } catch (ChannelRateLimited) {
            // the next one will do
        } catch (\Throwable $e) {
            $this->logger->warning('A messaging app refused the progress of an answer.', ['channel' => $thread->getChannel(), 'conversation_id' => $message->conversationId, 'error' => $e::class]);
        }
    }

    #[AsMessageHandler]
    public function approvalAsked(ChannelApprovalAsked $message): void
    {
        $approval = $this->approvals->find($message->approvalId);
        [$thread, $adapter] = $this->destination($approval?->getConversation());
        if (null === $approval || null === $thread || null === $adapter) {
            return;
        }

        try {
            $ref = $adapter->askApproval($thread->ref(), $this->view($approval, null));
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return;
        }

        if (null !== $ref) {
            $this->entityManager->persist(new ChannelMessageRef($thread, $ref, $approval));
            $this->entityManager->flush();
        }
    }

    #[AsMessageHandler]
    public function approvalAnswered(ChannelApprovalAnswered $message): void
    {
        $approval = $this->approvals->find($message->approvalId);
        $ref = null === $approval ? null : $this->refs->findOneByApproval($approval);
        [$thread, $adapter] = $this->destination($approval?->getConversation());
        if (null === $approval || null === $ref || null === $thread || null === $adapter) {
            return;
        }

        try {
            $adapter->resolveApproval($thread->ref(), $ref->getExternalRef(), $this->view($approval, $message->approved));
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return;
        }

        $this->entityManager->remove($ref);
        $this->entityManager->flush();
    }

    #[AsMessageHandler]
    public function privateNotice(ChannelPrivateNotice $message): void
    {
        try {
            $this->registry->adapter($message->channel)?->sendPrivately(new ExternalUser($message->externalUserId), $message->text);
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);
        }
    }

    /**
     * @return array{0: ChannelThread|null, 1: ChannelAdapterInterface|null}
     */
    private function destination(?Conversation $conversation): array
    {
        $thread = null === $conversation ? null : $this->threads->findOneByConversation($conversation);
        if (null === $thread) {
            return [null, null];
        }

        $adapter = $this->registry->adapter($thread->getChannel());
        if (null === $adapter) {
            $this->logger->warning('A conversation is held in a messaging app that is no longer set up; nothing sent.', [
                'channel' => $thread->getChannel(),
                'conversation_id' => $conversation->getId(),
            ]);
        }

        return [$thread, $adapter];
    }

    private function replyOf(Conversation $conversation, ?int $assistantMessageId, ChannelAdapterInterface $adapter, ?string $locale): RenderedReply
    {
        $answer = null === $assistantMessageId ? null : $this->messages->find($assistantMessageId);
        if ($answer instanceof ChatMessage && $answer->getConversation() === $conversation && '' !== trim((string) $answer->getContent())) {
            return $this->renderer->render((string) $answer->getContent(), $answer->getSources() ?? [], $adapter->capabilities(), $this->translator->trans('channel.reply.sources', [], null, $locale));
        }

        // no answer: the question of an approval says why, else the error the turn recorded, else nothing visible happened
        if ([] !== $this->approvals->findPendingByConversation($conversation)) {
            $text = $this->translator->trans('channel.reply.approval_needed', [], null, $locale);
        } else {
            $last = $this->messages->findOneBy(['conversation' => $conversation], ['id' => 'DESC']);
            $text = $last instanceof ChatMessage && $last->isError() && '' !== trim((string) $last->getContent())
                ? (string) $last->getContent()
                : $this->translator->trans('channel.reply.no_answer', [], null, $locale);
        }

        return $this->renderer->render($text, [], $adapter->capabilities());
    }

    private function view(ToolApprovalRequest $approval, ?bool $approved): ApprovalView
    {
        $locale = $approval->getConversation()?->getOwner()?->getLocale();
        $trans = fn (string $key): string => $this->translator->trans($key, [], null, $locale);
        $id = $approval->getId() ?? throw new \LogicException('A stored approval has an id.');

        return new ApprovalView(
            $trans('tool_approval.title'),
            trim($trans($approval->getToolLabel())."\n".$approval->getArgumentsSummary()),
            $trans('tool_approval.approve'),
            $trans('tool_approval.deny'),
            $this->tokens->issue($id, true),
            $this->tokens->issue($id, false),
            null === $approved ? null : $trans($approved ? 'tool_approval.approved' : 'tool_approval.denied'),
        );
    }
}
