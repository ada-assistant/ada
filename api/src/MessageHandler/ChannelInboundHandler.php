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
use App\Ai\Tier\ConfiguredTiers;
use App\Channel\ApprovalClick;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelLinkRequester;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelRegistry;
use App\Channel\ChannelSeen;
use App\Channel\InboundEvent;
use App\Channel\InboundKind;
use App\Entity\ChannelAccount;
use App\Entity\ChannelThread;
use App\Enum\ConversationSurface;
use App\Message\ChannelInbound;
use App\Message\ChannelWorking;
use App\Repository\ChannelAccountRepository;
use App\Repository\ChannelThreadRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        #[Autowire(service: 'limiter.channel_account')]
        private RateLimiterFactory $accountLimiter,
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

        // a blocked person signs in nowhere; a thread several people write in is not answered yet
        if ($account->getUser()->isBlocked() || !$event->direct) {
            return true;
        }

        if (!$this->accountLimiter->create($event->channel.'|'.$event->user->id)->consume()->isAccepted()) {
            $this->logger->warning('A messaging app account writes faster than its limit; message dropped.', [
                'channel' => $event->channel,
                'owner_id' => $account->getUser()->getId(),
            ]);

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
        if ('' === $text) {
            return true;
        }

        $open = null !== $thread && !$thread->isClosed() ? $thread : null;
        if (null !== $open && $open->isTurnRunning()) {
            return $this->wait($message);
        }

        try {
            $placeholder = $adapter->startReply($event->thread());
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return false;
        }

        $conversationId = null === $open
            ? $this->start($event, $account, $thread, $placeholder)
            : $this->append($open, $account, $text, $placeholder);

        if (null !== $adapter->capabilities()->workingIndicatorTtl) {
            $this->bus->dispatch(new ChannelWorking($conversationId));
        }

        return true;
    }

    // a line of Ada's own, outside any turn
    private function say(ChannelInbound $message, ChannelAdapterInterface $adapter, string $key, ChannelAccount $account): bool
    {
        try {
            $adapter->sendInThread($message->event->thread(), $this->translator->trans($key, [], null, $account->getUser()->getLocale()));
        } catch (ChannelRateLimited $e) {
            $this->bus->dispatch($message, [new DelayStamp($e->retryAfterSeconds * 1000)]);

            return false;
        }

        return true;
    }

    private function start(InboundEvent $event, ChannelAccount $account, ?ChannelThread $previous, ?string $placeholder): int
    {
        $conversation = $this->submitter->startConversation(
            mb_substr(trim($event->text), 0, self::MAX_TEXT_LENGTH),
            $account->getUser(),
            channel: new ChannelOrigin(ConversationSurface::DIRECT, $event->channel, $event->threadKey, null === $previous ? 0 : $previous->getGeneration() + 1, $placeholder),
        );

        return $conversation->getId() ?? throw new \LogicException('A started conversation has an id.');
    }

    private function append(ChannelThread $thread, ChannelAccount $account, string $text, ?string $placeholder): int
    {
        $conversation = $thread->getConversation();
        $conversationId = $conversation->getId() ?? throw new \LogicException('A stored conversation has an id.');

        // before the turn is queued: it may end before this handler returns
        $thread->setPlaceholderRef($placeholder)->beginTurn();
        $this->entityManager->flush();

        $this->submitter->appendMessage($conversationId, $text, $account->getUser()->getId(), $this->tiers->resolve($conversation->getModel())->name);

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
