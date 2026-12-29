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

namespace App\Messenger;

use App\Message\RunScheduledTask;
use App\Message\UserMessage;
use App\Repository\ConversationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Keeps two turns of one conversation (or of one device session, or of one scheduled task) from
 * running at the same time on different consumers.
 *
 * A turn whose key is held goes back to the queue as a **new** job with a delay: the first job is
 * acked (the message is returned without descending the stack), so nothing fails and the
 * delivery dedupe, which is keyed on the job, lets the copy through. The delay doubles up to 30s;
 * a holder that died releases the key by the TTL, which is what ends the wait.
 */
#[AsMessageMiddleware(bus: 'messenger.bus.default', after: RejectRedeliveredChatTurnMiddleware::class, before: 'send_message')]
final readonly class ChatTurnLockMiddleware implements MiddlewareInterface
{
    private const int MAX_DELAY_SECONDS = 30;

    public function __construct(
        private ChatTurnLock $lock,
        private ConversationRepository $conversations,
        // the bus carries this middleware: resolved on use, or the container would loop
        #[Autowire(service: 'messenger.bus.default', lazy: true)]
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();

        // on dispatch nothing runs yet: only a worker that received the message takes the key
        if ((!$message instanceof UserMessage && !$message instanceof RunScheduledTask) || null === $envelope->last(ReceivedStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        if (!$this->lock->acquire($this->keysFor($message))) {
            return $this->requeue($envelope, $message);
        }

        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $this->lock->release();
        }
    }

    /**
     * @return list<string>
     */
    private function keysFor(UserMessage|RunScheduledTask $message): array
    {
        if ($message instanceof RunScheduledTask) {
            return ['chat-turn.task.'.$message->taskId];
        }

        $keys = ['chat-turn.conversation.'.$message->conversationId];
        [$deviceId, $sessionId] = $this->conversations->findDeviceBinding($message->conversationId);

        if (null !== $sessionId) {
            $keys[] = 'chat-turn.device-session.'.$sessionId;
        } elseif (null !== $deviceId) {
            $keys[] = 'chat-turn.device.'.$deviceId;
        }

        return $keys;
    }

    private function requeue(Envelope $envelope, UserMessage|RunScheduledTask $message): Envelope
    {
        $attempt = $envelope->last(ChatTurnBusyStamp::class)->attempt ?? 0;
        $delay = min(self::MAX_DELAY_SECONDS, 2 ** $attempt);

        $this->logger->info('A chat turn found its conversation busy; putting it back in the queue.', [
            'conversation_id' => $message instanceof UserMessage ? $message->conversationId : null,
            'task_id' => $message instanceof RunScheduledTask ? $message->taskId : null,
            'attempt' => $attempt,
            'delay' => $delay,
        ]);

        $stamps = [new DelayStamp($delay * 1000), new ChatTurnBusyStamp($attempt + 1)];
        // back in the queue it came from: a terminal turn must not hop into the common one. A turn retried from
        // `failed` is routed again instead, or it would wait there for somebody to retry it once more
        $received = $envelope->last(ReceivedStamp::class);
        if (null !== $received && \in_array($received->getTransportName(), [ChatTurnRouter::COMMON, ChatTurnRouter::TERMINAL], true)) {
            $stamps[] = new TransportNamesStamp([$received->getTransportName()]);
        }

        $this->bus->dispatch(new Envelope($message, $stamps));

        return $envelope;
    }
}
