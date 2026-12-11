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

use App\Message\UserMessage;
use App\Repository\ChatDeliveryRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Drops a chat turn the transport delivered twice.
 *
 * The transport hands a message out again once it has been in handling for `redeliver_timeout`, and
 * `max_retries: 0` on the chat transport only stops a retry-on-exception, not a re-delivery. A
 * turn that outlives that timeout (1200s) therefore runs a second time: a duplicate assistant
 * answer and the quota billed twice.
 * Nothing else guards it — unlike RunScheduledTask, which dedupes on its own occurrence.
 *
 * Keyed on the **delivery** (TransportMessageIdStamp — the id of the queue row, stable across a
 * re-delivery), never on the chat message itself: "Retry" and "Regenerate"
 * (MessageSubmitter::resubmitLastUserMessage / regenerateLastResponse) deliberately re-dispatch
 * the very same user message, and each of those is a new job with a new id. A Messenger retry is
 * a new job too, so this cannot swallow one.
 *
 * Scoped to UserMessage on purpose. For a background job a re-delivery after a worker crash is
 * the recovery mechanism and must keep working; for a chat turn it is not wanted — the answer may
 * already be half-persisted, and the user has an explicit "Retry" button. That is the same call
 * `max_retries: 0` already makes.
 *
 * The claim is a row in `chat_delivery` whose primary key decides between workers, so it holds
 * with several consumers, and it fails closed: a database that cannot answer sends the message to
 * the failure transport (`max_retries: 0`) instead of letting a turn run twice.
 */
#[AsMessageMiddleware(bus: 'messenger.bus.default', before: 'send_message')]
final readonly class RejectRedeliveredChatTurnMiddleware implements MiddlewareInterface
{
    // twice the chat transport's redelivery timeout: a mark younger than this may belong to a run still holding the job
    private const int TTL_SECONDS = 2400;

    public function __construct(
        private ChatDeliveryRepository $deliveries,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();

        // on dispatch there is no ReceivedStamp yet — claiming there would mark the job before
        // the worker ever sees it, and every turn would then look like a duplicate
        if (!$message instanceof UserMessage || null === $envelope->last(ReceivedStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $deliveryId = $envelope->last(TransportMessageIdStamp::class)?->getId();

        // no transport id (in-memory/sync transports): nothing to deduplicate on, so let it run
        // rather than guess — this is the pre-existing behaviour
        if (null === $deliveryId) {
            return $stack->next()->handle($envelope, $stack);
        }

        if (!$this->claim((string) $deliveryId)) {
            $this->logger->warning('Chat turn already handled for this delivery; skipping the re-delivered job.', [
                'conversation_id' => $message->conversationId,
                'delivery_id' => $deliveryId,
            ]);

            // returned without descending the stack: the worker acks it like a normal success,
            // which is what removes the duplicate from the queue for good
            return $envelope;
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private function claim(string $deliveryId): bool
    {
        return $this->deliveries->claim($deliveryId, new \DateTimeImmutable(), self::TTL_SECONDS);
    }
}
