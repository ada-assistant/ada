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

namespace App\EventListener;

use App\Ai\Event\ConversationTurnEnded;
use App\Ai\Event\ToolApprovalRequested;
use App\Ai\Event\ToolApprovalResolved;
use App\Message\ChannelApprovalAnswered;
use App\Message\ChannelApprovalAsked;
use App\Message\ChannelTurnOutcome;
use App\Repository\ConversationRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands what happens in a messaging app conversation over to the `channels` queue. Nothing is sent
 * from here: a chat worker must never wait on a platform, and one consumer keeps the posts in order.
 */
final readonly class ChannelRelayListener
{
    public function __construct(
        private ConversationRepository $conversations,
        private MessageBusInterface $bus,
    ) {
    }

    #[AsEventListener]
    public function turnEnded(ConversationTurnEnded $event): void
    {
        if ($this->isHeldInAnApp($event->conversationId)) {
            $this->bus->dispatch(new ChannelTurnOutcome($event->conversationId, $event->assistantMessageId));
        }
    }

    #[AsEventListener]
    public function approvalRequested(ToolApprovalRequested $event): void
    {
        if ($this->isHeldInAnApp($event->conversationId)) {
            $this->bus->dispatch(new ChannelApprovalAsked($event->approvalId));
        }
    }

    #[AsEventListener]
    public function approvalResolved(ToolApprovalResolved $event): void
    {
        if ($this->isHeldInAnApp($event->conversationId)) {
            $this->bus->dispatch(new ChannelApprovalAnswered($event->approvalId, $event->approved));
        }
    }

    private function isHeldInAnApp(int $conversationId): bool
    {
        return null !== $this->conversations->find($conversationId)?->getChannel();
    }
}
