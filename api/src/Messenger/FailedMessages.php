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

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * The failure queue, as the administration reads and empties it. Nothing of a message is handled here:
 * sending one again puts it back on its own transport, for its own worker.
 */
class FailedMessages
{
    public const int LIMIT = 200;

    public function __construct(
        #[Autowire(service: 'messenger.failed_message_repository')]
        private readonly FailedMessageRepository $repository,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<FailedMessage> the oldest first, LIMIT at most */
    public function list(): array
    {
        if (!$this->tableExists()) {
            return [];
        }

        $messages = [];
        foreach ($this->repository->all(limit: self::LIMIT) as $envelope) {
            $messages[] = $this->describe($envelope);
        }

        return $messages;
    }

    public function count(): int
    {
        return $this->tableExists() ? (int) $this->repository->count() : 0;
    }

    public function find(string $id): ?FailedMessage
    {
        $envelope = $this->envelope($id);

        return null === $envelope ? null : $this->describe($envelope);
    }

    /** false when the message is gone, or is not one that may be sent again */
    public function retry(string $id): bool
    {
        $envelope = $this->envelope($id);
        if (null === $envelope || !FailedMessagePolicy::isReplayable($envelope->getMessage())) {
            return false;
        }

        $this->repository->redispatch($envelope);

        return true;
    }

    public function delete(string $id): bool
    {
        $envelope = $this->envelope($id);
        if (null === $envelope) {
            return false;
        }

        $this->repository->remove($envelope);

        return true;
    }

    public function deleteFailedBefore(\DateTimeImmutable $threshold): int
    {
        if (!$this->tableExists()) {
            return 0;
        }

        // collected first: removing while the listing is being read would move its cursor
        $old = [];
        foreach ($this->repository->all() as $envelope) {
            $failedAt = $envelope->last(RedeliveryStamp::class)?->getRedeliveredAt();
            if (null !== $failedAt && $failedAt < $threshold) {
                $old[] = $envelope;
            }
        }
        foreach ($old as $envelope) {
            $this->repository->remove($envelope);
        }

        return \count($old);
    }

    public function purge(int $days): int
    {
        return $this->deleteFailedBefore(\DateTimeImmutable::createFromInterface($this->clock->now())->modify(\sprintf('-%d days', $days)));
    }

    private function envelope(string $id): ?Envelope
    {
        // the Doctrine transport casts the id: only digits may reach it
        return ctype_digit($id) && $this->tableExists() ? $this->repository->find($id) : null;
    }

    private function describe(Envelope $envelope): FailedMessage
    {
        $message = $envelope->getMessage();
        $failure = $envelope->last(RedeliveryStamp::class);
        $ids = [];
        foreach (['conversationId', 'taskId', 'ownerId'] as $property) {
            $value = get_object_vars($message)[$property] ?? null;
            $ids[$property] = \is_int($value) ? $value : null;
        }

        return new FailedMessage(
            (string) FailedMessageRepository::getMessageId($envelope),
            (new \ReflectionClass($message))->getShortName(),
            $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName(),
            null === $failure ? null : \DateTimeImmutable::createFromInterface($failure->getRedeliveredAt()),
            \count($envelope->all(RedeliveryStamp::class)),
            $envelope->last(ErrorDetailsStamp::class)?->getExceptionClass(),
            FailedMessagePolicy::isReplayable($message),
            $ids['conversationId'],
            $ids['taskId'],
            $ids['ownerId'],
        );
    }

    private function tableExists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist(['messenger_messages']);
    }
}
