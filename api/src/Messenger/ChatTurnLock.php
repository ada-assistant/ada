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

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The locks a chat turn holds while it runs: one per conversation, and one per device session so
 * that a CLI never gets two interleaved tool calls. They live in the database, which every worker
 * shares.
 *
 * The TTL equals the transport's redelivery timeout (1200s) and whatever runs inside the turn calls refresh(), so
 * a lock only expires when its worker died — and then a second turn may legitimately start.
 */
class ChatTurnLock implements ResetInterface
{
    public const int TTL_SECONDS = 1200;

    // a refresh writes a row: once a minute is plenty for a 20 minute lock
    private const float REFRESH_EVERY = 60.0;

    /** @var list<SharedLockInterface> */
    private array $held = [];
    private float $refreshedAt = 0.0;

    public function __construct(
        #[Autowire(service: 'app.chat_turn_lock_factory')]
        private readonly LockFactory $factory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * All or nothing, and never waits: a busy key hands the message back to the queue.
     *
     * @param list<string> $keys
     */
    public function acquire(array $keys): bool
    {
        $this->release();

        foreach ($keys as $key) {
            $lock = $this->factory->createLock($key, self::TTL_SECONDS);

            if (!$lock->acquire()) {
                $this->release();

                return false;
            }

            $this->held[] = $lock;
        }

        $this->refreshedAt = microtime(true);

        return true;
    }

    public function refresh(): void
    {
        if ([] === $this->held || microtime(true) - $this->refreshedAt < self::REFRESH_EVERY) {
            return;
        }

        $this->refreshedAt = microtime(true);

        foreach ($this->held as $lock) {
            try {
                $lock->refresh();
            } catch (LockException $e) {
                // lost to an expiry: the turn goes on, there is nothing better to do mid-stream
                $this->logger->warning('A chat turn lost its lock.', ['exception' => $e]);
            }
        }
    }

    public function release(): void
    {
        foreach ($this->held as $lock) {
            try {
                $lock->release();
            } catch (LockException) {
            }
        }

        $this->held = [];
    }

    public function reset(): void
    {
        $this->release();
        $this->held = [];
        $this->refreshedAt = 0.0;
    }
}
