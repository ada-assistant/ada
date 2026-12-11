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

namespace App\Tests\Mcp;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\McpConnector;
use App\Entity\User;
use App\Entity\UserDevice;
use App\Mcp\ConnectorAuthNotifier;
use App\Mercure\ConversationEventPublisher;
use PHPUnit\Framework\TestCase;

final class ConnectorAuthNotifierTest extends TestCase
{
    private function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity::class, 'id'))->setValue($entity, $id);

        return $entity;
    }

    private function context(): ConversationContext
    {
        $conversation = $this->withId((new Conversation())->setOwner($this->withId(new User(), 3)), 42);
        $context = new ConversationContext();
        $context->set($conversation);

        return $context;
    }

    public function testItTellsTheOpenConversationWhichConnectorNeedsASignIn(): void
    {
        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::once())->method('publishConnectorAuthRequired')->with(3, 42, 5, 'Cookbook');

        (new ConnectorAuthNotifier($this->context(), $publisher))->notify($this->withId((new McpConnector())->setLabel('Cookbook'), 5));
    }

    public function testADeviceIsNotSomethingTheUserSignsInTo(): void
    {
        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::never())->method('publishConnectorAuthRequired');

        (new ConnectorAuthNotifier($this->context(), $publisher))->notify(new UserDevice());
    }

    public function testWithoutAConversationThereIsNobodyToTell(): void
    {
        $publisher = $this->createMock(ConversationEventPublisher::class);
        $publisher->expects(self::never())->method('publishConnectorAuthRequired');

        (new ConnectorAuthNotifier(new ConversationContext(), $publisher))->notify($this->withId((new McpConnector())->setLabel('Cookbook'), 5));
    }
}
