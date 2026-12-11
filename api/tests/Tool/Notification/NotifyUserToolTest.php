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

namespace App\Tests\Tool\Notification;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\User;
use App\Enum\ConversationType;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Notification\NotificationDispatcher;
use App\Tool\Notification\NotifyUserTool;
use PHPUnit\Framework\TestCase;

final class NotifyUserToolTest extends TestCase
{
    public function testTheNotificationPointsAtTheConversationItCameFrom(): void
    {
        $owner = new User();
        $conversation = (new Conversation())->setOwner($owner);
        $dispatcher = $this->createMock(NotificationDispatcher::class);
        $dispatcher->expects(self::once())->method('notify')->with(
            $owner,
            'Parcel arrived',
            'At the front desk.',
            NotificationImportance::HIGH,
            '/chat/'.$conversation->getUuid(),
            false,
            NotificationKind::AGENT_NOTICE,
            $conversation,
        );

        $result = json_decode($this->tool($conversation, $dispatcher)('Parcel arrived', 'At the front desk.', 'HIGH'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertTrue($result['notified']);
        self::assertSame('high', $result['importance']);
    }

    public function testAScheduledRunDoesNotNotifyTwice(): void
    {
        $conversation = (new Conversation())->setOwner(new User())->setType(ConversationType::SCHEDULED);
        $dispatcher = $this->createMock(NotificationDispatcher::class);
        $dispatcher->expects(self::never())->method('notify');

        $result = json_decode($this->tool($conversation, $dispatcher)('Done'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertFalse($result['notified']);
    }

    public function testAnUnknownImportanceIsRefused(): void
    {
        $conversation = (new Conversation())->setOwner(new User());

        $this->expectException(\InvalidArgumentException::class);

        $this->tool($conversation, $this->createStub(NotificationDispatcher::class))('Done', importance: 'critical');
    }

    private function tool(Conversation $conversation, NotificationDispatcher $dispatcher): NotifyUserTool
    {
        $context = new ConversationContext();
        $context->set($conversation);

        return new NotifyUserTool($context, $dispatcher);
    }
}
