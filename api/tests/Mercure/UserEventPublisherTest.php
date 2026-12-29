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

namespace App\Tests\Mercure;

use App\Entity\Conversation;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\ConversationSurface;
use App\Mercure\UserEventPublisher;
use App\Repository\ConversationRepository;
use App\Repository\NotificationRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final class UserEventPublisherTest extends TestCase
{
    public function testConversationUpdatedCarriesTheSidebarFields(): void
    {
        $project = new Project();
        (new \ReflectionProperty(Project::class, 'id'))->setValue($project, 5);
        $conversation = $this->conversation()->setTitle('Hello')->setProject($project);

        [$update, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationUpdated($conversation));

        self::assertSame(['user/7'], $update->getTopics());
        self::assertTrue($update->isPrivate());
        self::assertSame('conversation_updated', $payload['type']);
        self::assertSame(42, $payload['id']);
        self::assertSame((string) $conversation->getUuid(), $payload['uuid']);
        self::assertSame('Hello', $payload['title']);
        self::assertFalse($payload['favorite']);
        self::assertSame(5, $payload['project_id']);
    }

    public function testConversationActivityCarriesTheUnreadTotalAndTheBadge(): void
    {
        $conversation = $this->conversation();

        [, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationActivity($conversation, true), unreadTotal: 3);

        self::assertSame(['type' => 'conversation_activity', 'id' => 42, 'unread' => true, 'unread_total' => 3, 'badge' => 3], $payload);
    }

    public function testConversationTurnSaysWhetherTheTurnIsRunning(): void
    {
        $conversation = $this->conversation();

        [$update, $started] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationTurn($conversation, true));
        [, $ended] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationTurn($conversation, false));

        self::assertSame(['user/7'], $update->getTopics());
        self::assertSame(['type' => 'conversation_turn', 'id' => 42, 'running' => true], $started);
        self::assertFalse($ended['running']);
    }

    public function testConversationRemovedNeedsOnlyPrimitives(): void
    {
        $owner = $this->owner();

        [$update, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationRemoved(42, $owner));

        self::assertSame(['user/7'], $update->getTopics());
        self::assertSame(['type' => 'conversation_removed', 'id' => 42], $payload);
    }

    public function testTheInboxCounterIsPublishedOnTheUserTopic(): void
    {
        $owner = $this->owner();

        [$update, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->notification($owner), 2);

        self::assertSame(['user/7'], $update->getTopics());
        self::assertTrue($update->isPrivate());
        self::assertSame(['type' => 'notification', 'unread' => 2, 'badge' => 2], $payload);
    }

    public function testARewrittenMemoryThemeIsAnnouncedByItsIdOnly(): void
    {
        $owner = $this->owner();

        [$update, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->memoryThemeWritten($owner, 12));

        self::assertSame(['user/7'], $update->getTopics());
        self::assertTrue($update->isPrivate());
        self::assertSame(['type' => 'memory_theme', 'id' => 12], $payload);
    }

    public function testNothingIsPublishedForAnOwnerlessConversation(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');

        $publisher = new UserEventPublisher($hub, $this->createStub(ConversationRepository::class), $this->createStub(NotificationRepository::class));
        $publisher->conversationUpdated(new Conversation());
        $publisher->conversationTurn(new Conversation(), true);
    }

    public function testATemporaryConversationNeverReachesTheSidebar(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');
        $conversation = $this->conversation()->setTemporary(true);

        $publisher = new UserEventPublisher($hub, $this->createStub(ConversationRepository::class), $this->createStub(NotificationRepository::class));
        $publisher->conversationUpdated($conversation);
        $publisher->conversationActivity($conversation, true);
    }

    public function testTheBrowserHearsNothingOfATerminalConversationThatWasNotShared(): void
    {
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::never())->method('publish');
        $conversation = $this->conversation()->setSurface(ConversationSurface::CLI);

        $publisher = new UserEventPublisher($hub, $this->createStub(ConversationRepository::class), $this->createStub(NotificationRepository::class));
        $publisher->conversationUpdated($conversation);
        $publisher->conversationActivity($conversation, true);
        $publisher->conversationTurn($conversation, true);
    }

    public function testASharedTerminalConversationReachesTheSidebar(): void
    {
        $conversation = $this->conversation()->setSurface(ConversationSurface::CLI)->setWebVisible(true);

        [, $payload] = $this->publish(static fn (UserEventPublisher $p) => $p->conversationTurn($conversation, true));

        self::assertSame('conversation_turn', $payload['type']);
    }

    /**
     * @param callable(UserEventPublisher): void $call
     *
     * @return array{0: Update, 1: array<string, mixed>}
     */
    private function publish(callable $call, int $unreadTotal = 0): array
    {
        $published = null;
        $hub = $this->createMock(HubInterface::class);
        $hub->expects(self::once())->method('publish')->willReturnCallback(static function (Update $update) use (&$published): string {
            $published = $update;

            return '';
        });
        $repository = $this->createStub(ConversationRepository::class);
        $repository->method('countUnreadByOwner')->willReturn($unreadTotal);

        $notifications = $this->createStub(NotificationRepository::class);
        $notifications->method('countUnreadByOwner')->willReturn($unreadTotal);
        $notifications->method('countAttentionByOwner')->willReturn($unreadTotal);

        $call(new UserEventPublisher($hub, $repository, $notifications));

        self::assertInstanceOf(Update::class, $published);

        return [$published, json_decode((string) $published->getData(), true, flags: \JSON_THROW_ON_ERROR)];
    }

    private function owner(): User
    {
        $owner = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($owner, 7);

        return $owner;
    }

    private function conversation(): Conversation
    {
        $conversation = (new Conversation())->setOwner($this->owner());
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 42);

        return $conversation;
    }
}
