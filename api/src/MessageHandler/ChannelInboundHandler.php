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

use App\Ai\ChannelOrigin;
use App\Ai\MessageSubmitter;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Tier\ConfiguredTiers;
use App\Attachment\AttachmentException;
use App\Attachment\PreparedAttachment;
use App\Attachment\UploadValidator;
use App\Channel\ApprovalClick;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelAttachmentSourceInterface;
use App\Channel\ChannelLinkRequester;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelRegistry;
use App\Channel\ChannelSeen;
use App\Channel\InboundEvent;
use App\Channel\InboundKind;
use App\Channel\SharedThreadContext;
use App\Entity\ChannelAccount;
use App\Entity\ChannelThread;
use App\Enum\ConversationSurface;
use App\Enum\TierSurface;
use App\Message\ChannelInbound;
use App\Message\ChannelWorking;
use App\Repository\ChannelAccountRepository;
use App\Repository\ChannelThreadRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns what a messaging app said into a turn of the right person's conversation. Runs on the
 * `channels` transport, which has one consumer: two messages of a thread are handled in order.
 */
#[AsMessageHandler]
final readonly class ChannelInboundHandler
{
    // a message waits for the turn in progress in its thread: 5 s at a time, 10 minutes at most
    private const int WAIT_MS = 5000;
    private const int MAX_ATTEMPTS = 120;
    public const int MAX_TEXT_LENGTH = 32000;

    public function __construct(
        private ChannelRegistry $registry,
        private ChannelSeen $seen,
        private ChannelAccountRepository $accounts,
        private ChannelThreadRepository $threads,
        private MessageSubmitter $submitter,
        private ConfiguredTiers $tiers,
        private ApprovalClick $clicks,
        private ChannelLinkRequester $links,
        private ChatCancellation $cancellation,
        private UploadValidator $uploads,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        #[Autowire(service: 'limiter.channel_account')]
        private RateLimiterFactory $accountLimiter,
        #[Autowire(service: 'limiter.channel_thread')]
        private RateLimiterFactory $threadLimiter,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(ChannelInbound $message): void
    {
        $event = $message->event;
        $adapter = $this->registry->adapter($event->channel);
        if (null === $adapter) {
            $this->logger->warning('An event came from a messaging app that is not set up; ignored.', ['channel' => $event->channel]);

            return;
        }

        if ($this->seen->has($event)) {
            return;
        }

        $handled = match ($event->kind) {
            InboundKind::ACTION => $this->click($event),
            InboundKind::MESSAGE => $this->message($message, $adapter),
            // context of a shared thread: nothing reads it yet
            InboundKind::OBSERVED => true,
        };

        if ($handled) {
            $this->seen->mark($event);
        }
    }

    private function click(InboundEvent $event): bool
    {
        $this->clicks->handle($event);

        return true;
    }

    // false when the message was put back in the queue: it is not handled yet
    private function message(ChannelInbound $message, ChannelAdapterInterface $adapter): bool
    {
        $event = $message->event;
        $account = $this->accounts->findOneByExternal($event->channel, $event->user->id);
        if (!$account instanceof ChannelAccount) {
            $this->links->request($event, $adapter);

            return true;
        }

        if ($account->getUser()->isBlocked()) {
            return true;
        }

        if (self::asksToStop($event)) {
            $this->stop($event);

            return true;
        }

        // the other commands are a private chat's
        if (!$event->direct && null !== $event->command) {
            return true;
        }

        if (!$this->accountLimiter->create($event->channel.'|'.$event->user->id)->consume()->isAccepted()) {
            $this->logger->warning('A messaging app account writes faster than its limit; message dropped.', [
                'channel' => $event->channel,
                'owner_id' => $account->getUser()->getId(),
            ]);

            return true;
        }

        if (!$event->direct && !$this->threadLimiter->create($event->channel.'|'.$event->threadKey)->consume()->isAccepted()) {
            $this->logger->warning('A thread of a messaging app asks faster than its limit; message dropped.', ['channel' => $event->channel]);

            return true;
        }

        $thread = $this->threads->findLatest($event->channel, $event->threadKey);

        if (InboundEvent::COMMAND_NEW === $event->command) {
            if (null !== $thread && !$thread->isClosed()) {
                $thread->close();
                $this->entityManager->flush();
            }

            return $this->say($message, $adapter, 'channel.command.new', $account);
        }

        if (InboundEvent::COMMAND_START === $event->command) {
            return $this->say($message, $adapter, 'channel.command.start', $account);
        }

        $text = mb_substr(trim($event->text), 0, self::MAX_TEXT_LENGTH);
        if ('' === $text && [] === $event->attachments) {
            return true;
        }

        $open = $this->stillOpen($thread, $account, $event);
        if (null !== $open && $open->isTurnRunning()) {
            return $this->wait($message);
        }

        $downloaded = [];
        try {
            $files = $this->attached($event, $adapter, $this->tiers->resolve($open?->getConversation()->getModel(), TierSurface::WEB)->vision, $downloaded);
            if ('' === $text && [] === $files) {
                return $this->say($message, $adapter, 'channel.attachment.unreadable', $account);
            }

            $context = $event->direct ? null : $this->context($event, $adapter, $open, $account);
            $placeholder = $adapter->startReply($event->thread());

            $conversationId = null === $open
                ? $this->start($event, $account, $thread, $placeholder, $text, $context, $files)
                : $this->append($open, $text, $placeholder, $context, $files);
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return false;
        } catch (AttachmentException $e) {
            // the same sentence the web app shows: the type, the size or the model is what is wrong
            return $this->say($message, $adapter, $e->messageKey, $account, $e->parameters);
        } finally {
            // stored files are copies
            array_map(static fn (string $path): bool => @unlink($path), $downloaded);
        }

        if (null !== $adapter->capabilities()->workingIndicatorTtl) {
            $this->bus->dispatch(new ChannelWorking($conversationId));
        }

        return true;
    }

    // where a platform has no command, the word alone says it, after the mention that addressed it
    private static function asksToStop(InboundEvent $event): bool
    {
        return InboundEvent::COMMAND_STOP === $event->command || 1 === preg_match('#^(?:@\S+\s+)?/?stop[.!]?$#iu', trim($event->text));
    }

    /**
     * Anyone who may write in the thread may stop its answer: the streamer reads the flag within a
     * moment, and the turn ends as any other, with what was written so far. With no turn running
     * there is nothing to do, and "stop" is never a question to answer.
     */
    private function stop(InboundEvent $event): void
    {
        $thread = $this->threads->findLatest($event->channel, $event->threadKey);
        if (null === $thread || $thread->isClosed() || !$thread->isTurnRunning() || $thread->getConversation()->isShared() === $event->direct) {
            return;
        }

        $this->cancellation->request($thread->getConversation()->getId() ?? throw new \LogicException('A stored conversation has an id.'));
    }

    /**
     * The files of a message, checked like an upload of the web app: the whole batch or nothing,
     * the type read from the bytes. One that cannot be fetched is left out, the message still counts.
     *
     * @param list<string> $downloaded the temporary files written, for the caller to remove
     *
     * @return list<PreparedAttachment>
     *
     * @throws AttachmentException
     * @throws ChannelRateLimited
     */
    private function attached(InboundEvent $event, ChannelAdapterInterface $adapter, bool $vision, array &$downloaded): array
    {
        if ([] === $event->attachments || !$adapter instanceof ChannelAttachmentSourceInterface) {
            return [];
        }

        $limits = $this->uploads->limits();
        if (\count($event->attachments) > $limits->maxFiles) {
            throw new AttachmentException('attachment.error.too_many', 422, ['max' => $limits->maxFiles]);
        }

        $files = [];
        foreach ($event->attachments as $attachment) {
            // refused on what the platform announces, before a byte is fetched
            if (null !== $attachment->size && $attachment->size > $limits->maxFileBytes) {
                throw new AttachmentException('attachment.error.too_large', 413, ['name' => $attachment->name, 'max' => max(1, intdiv($limits->maxFileBytes, 1024 * 1024))]);
            }

            try {
                $path = $adapter->downloadAttachment($attachment, $limits->maxFileBytes);
            } catch (ChannelRateLimited $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                $this->logger->warning('A file joined to a message could not be read from its messaging app.', ['channel' => $event->channel, 'error' => $e::class]);
                continue;
            }
            $downloaded[] = $path;
            $files[] = new UploadedFile($path, $attachment->name, test: true);
        }

        return $this->uploads->prepare($files, $vision);
    }

    // a line of Ada's own, outside any turn
    /**
     * @param array<string, scalar> $parameters
     */
    private function say(ChannelInbound $message, ChannelAdapterInterface $adapter, string $key, ChannelAccount $account, array $parameters = []): bool
    {
        try {
            $adapter->sendInThread($message->event->thread(), $this->translator->trans($key, $parameters, null, $account->getUser()->getLocale()));
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return false;
        }

        return true;
    }

    /**
     * The thread a message continues, or null when it opens one. A private chat belongs to who writes
     * in it. A thread several people write in belongs to who first asked, and anyone linked may go
     * on in it at that person's expense: once they are gone from the platform or blocked, the thread
     * is closed and the next question opens one of the asker's own.
     */
    private function stillOpen(?ChannelThread $thread, ChannelAccount $account, InboundEvent $event): ?ChannelThread
    {
        if (null === $thread || $thread->isClosed()) {
            return null;
        }

        $conversation = $thread->getConversation();
        $owner = $conversation->getOwner();
        $stands = match (true) {
            null === $owner, $conversation->isShared() === $event->direct => false,
            $event->direct => $owner->getId() === $account->getUser()->getId(),
            default => !$owner->isBlocked() && $this->accounts->isLinked($owner, $event->channel),
        };
        if ($stands) {
            return $thread;
        }

        $thread->close();
        $this->entityManager->flush();

        return null;
    }

    /**
     * @throws ChannelRateLimited
     */
    private function context(InboundEvent $event, ChannelAdapterInterface $adapter, ?ChannelThread $open, ChannelAccount $account): SharedThreadContext
    {
        $since = $open?->getLastContextRef();
        $asker = '' !== $event->user->displayName ? $event : $event->named($account->getDisplayName());
        if (!$adapter->capabilities()->canFetchHistory) {
            return SharedThreadContext::none($asker, $since);
        }

        try {
            return SharedThreadContext::of($asker, $adapter->fetchContext($event->thread(), $since), $since);
        } catch (ChannelRateLimited $e) {
            throw $e;
        } catch (\Throwable $e) {
            // the question is still worth answering without what came before it
            $this->logger->warning('The context of a thread could not be read from its messaging app.', ['channel' => $event->channel, 'error' => $e::class]);

            return SharedThreadContext::none($asker, $since);
        }
    }

    /**
     * @param list<PreparedAttachment> $files
     */
    private function start(InboundEvent $event, ChannelAccount $account, ?ChannelThread $previous, ?string $placeholder, string $text, ?SharedThreadContext $context, array $files): int
    {
        $conversation = $this->submitter->startConversation(
            $context?->attachedTo($text) ?? $text,
            $account->getUser(),
            attachments: $files,
            channel: new ChannelOrigin(
                $event->direct ? ConversationSurface::DIRECT : ConversationSurface::SHARED,
                $event->channel,
                $event->threadKey,
                null === $previous ? 0 : $previous->getGeneration() + 1,
                $placeholder,
                $context?->authorName,
                $context?->lastRef,
            ),
        );

        return $conversation->getId() ?? throw new \LogicException('A started conversation has an id.');
    }

    /**
     * @param list<PreparedAttachment> $files
     */
    private function append(ChannelThread $thread, string $text, ?string $placeholder, ?SharedThreadContext $context, array $files): int
    {
        $conversation = $thread->getConversation();
        $conversationId = $conversation->getId() ?? throw new \LogicException('A stored conversation has an id.');

        // before the turn is queued: it may end before this handler returns
        $thread->setPlaceholderRef($placeholder)->beginTurn();
        if (null !== $context) {
            $thread->setLastContextRef($context->lastRef);
        }
        $this->entityManager->flush();

        // the owner's turn and quota, whoever wrote
        $this->submitter->appendMessage($conversationId, $context?->attachedTo($text) ?? $text, $conversation->getOwner()?->getId(), $this->tiers->resolveFor($conversation)->name, attachments: $files, authorName: $context?->authorName);

        return $conversationId;
    }

    /**
     * The chat workers would already refuse to run two turns of one conversation at once, but only
     * after the second message is stored: the first turn would then read both. Waiting here keeps
     * one message per turn.
     */
    private function wait(ChannelInbound $message): bool
    {
        if ($message->attempt >= self::MAX_ATTEMPTS) {
            $this->logger->warning('A message waited too long for the turn in progress in its thread; dropped.', ['channel' => $message->event->channel]);

            return true;
        }

        $this->bus->dispatch(new ChannelInbound($message->event, $message->attempt + 1), [new DelayStamp(self::WAIT_MS)]);

        return false;
    }
}
