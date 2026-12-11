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

namespace App\Mcp;

use App\Ai\ConversationContext;
use App\Entity\McpConnector;
use App\Mercure\ConversationEventPublisher;

/**
 * Tells the open conversation that a connector needs the user to sign in (again): the tool call
 * itself only reports it to the model, the user is the one who can act.
 */
class ConnectorAuthNotifier
{
    public function __construct(
        private readonly ConversationContext $conversationContext,
        private readonly ConversationEventPublisher $publisher,
    ) {
    }

    public function notify(RemoteToolSourceInterface $source): void
    {
        $conversation = $this->conversationContext->get();
        $userId = $conversation?->getOwner()?->getId();
        $conversationId = $conversation?->getId();

        if (!$source instanceof McpConnector || null === $userId || null === $conversationId || null === $source->getId()) {
            return;
        }

        $this->publisher->publishConnectorAuthRequired($userId, $conversationId, $source->getId(), (string) $source->getLabel());
    }
}
