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

namespace App\Channel;

use App\Entity\Conversation;
use App\Message\ChannelReplyProgress;
use App\Repository\ChannelThreadRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Lets a thread of a messaging app follow an answer being written. It runs in a chat worker, which
 * never talks to a platform: it only queues what to show, a few times a turn rather than at every
 * token, since a platform limits how often a message is edited.
 */
final class ChannelProgressRelay implements ResetInterface
{
    public const int INTERVAL_SECONDS = 2;

    /** @var array<int, bool> whether the conversation's thread shows a message that can be edited */
    private array $live = [];
    /** @var array<int, int> */
    private array $lastAt = [];
    /** @var array<int, string> */
    private array $lastShown = [];

    public function __construct(
        private readonly ChannelThreadRepository $threads,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    public function reset(): void
    {
        $this->live = [];
        $this->lastAt = [];
        $this->lastShown = [];
    }

    public function progress(Conversation $conversation, string $text, ?string $toolLabel): void
    {
        $id = $conversation->getId();
        if (null === $id || null === $conversation->getChannel()) {
            return;
        }

        $this->live[$id] ??= null !== $this->threads->findOneByConversation($conversation)?->getPlaceholderRef();
        $shown = '' !== trim($text) ? $text : (string) $toolLabel;
        $now = $this->clock->now()->getTimestamp();
        if (!$this->live[$id] || '' === $shown || $shown === ($this->lastShown[$id] ?? null) || $now - ($this->lastAt[$id] ?? 0) < self::INTERVAL_SECONDS) {
            return;
        }

        $this->lastAt[$id] = $now;
        $this->lastShown[$id] = $shown;
        $this->bus->dispatch(new ChannelReplyProgress($id, $text, '' !== trim($text) ? null : $toolLabel, $now));
    }
}
