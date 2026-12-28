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

use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Health\HeartbeatRepository;
use Psr\Clock\ClockInterface;

/**
 * Which queue a turn waits in. A terminal turn reads, edits and runs commands for minutes: it has a
 * queue and a worker of its own, so that two developers at work do not hold the two turns the whole
 * instance can run at once. Only while that worker is alive: an installation whose compose file
 * predates it (or whose `worker-cli` is down) keeps sending terminal turns to the common queue,
 * where they wait like any other instead of never being picked up.
 */
final readonly class ChatTurnRouter
{
    public const string COMMON = 'chat';
    public const string TERMINAL = 'chat_cli';

    public function __construct(
        private HeartbeatRepository $heartbeats,
        private ClockInterface $clock,
    ) {
    }

    public function transportFor(?Conversation $conversation): string
    {
        return ConversationSurface::CLI === $conversation?->getSurface() && $this->terminalWorkerIsAlive() ? self::TERMINAL : self::COMMON;
    }

    private function terminalWorkerIsAlive(): bool
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        try {
            foreach ($this->heartbeats->all() as $row) {
                $parts = $row->parts();
                if (null !== $parts && 'worker' === $parts['kind'] && \in_array(self::TERMINAL, explode(',', $parts['detail']), true) && $row->isAlive($now)) {
                    return true;
                }
            }
        } catch (\Throwable) {
            // a table that cannot be read says nothing about the worker: the common queue always has one
        }

        return false;
    }
}
