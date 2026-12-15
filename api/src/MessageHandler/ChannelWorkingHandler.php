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

use App\Channel\ChannelRateLimited;
use App\Channel\ChannelRegistry;
use App\Message\ChannelWorking;
use App\Repository\ChannelThreadRepository;
use App\Repository\ConversationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsMessageHandler]
final readonly class ChannelWorkingHandler
{
    public function __construct(
        private ConversationRepository $conversations,
        private ChannelThreadRepository $threads,
        private ChannelRegistry $registry,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ChannelWorking $message): void
    {
        $conversation = $this->conversations->find($message->conversationId);
        $thread = null === $conversation ? null : $this->threads->findOneByConversation($conversation);
        $adapter = null === $thread ? null : $this->registry->adapter($thread->getChannel());
        $ttl = $adapter?->capabilities()->workingIndicatorTtl;

        if (null === $conversation || null === $thread || null === $adapter || null === $ttl || $ttl < 1) {
            return;
        }

        if (!$thread->isTurnRunning()) {
            return;
        }

        try {
            $adapter->indicateWorking($thread->ref());
        } catch (ChannelRateLimited) {
            // an indicator is not worth insisting on: the next beat tries again
        }

        $this->bus->dispatch(new ChannelWorking($message->conversationId, $message->beat + 1), [new DelayStamp($ttl * 1000)]);
    }
}
