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

namespace App\Tests\Controller\Api\Web;

use App\Entity\Conversation;
use App\Entity\Notification;
use App\Entity\User;
use App\Enum\NotificationImportance;
use App\Enum\NotificationKind;
use App\Factory\ConversationFactory;
use App\Factory\NotificationFactory;
use App\Factory\UserFactory;
use App\Mercure\UserEventPublisher;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class NotificationApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    public function testItRequiresAuthentication(): void
    {
        $this->api($this->client, 'GET', '/api/web/notifications');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListIsTheOwnersNewestFirst(): void
    {
        $user = $this->signIn();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        NotificationFactory::createOne(['owner' => $user, 'title' => 'Old', 'readAt' => new \DateTimeImmutable()]);
        NotificationFactory::createOne([
            'owner' => $user,
            'title' => 'Briefing failed',
            'body' => 'The model gave no answer.',
            'kind' => NotificationKind::TASK_FAILURE,
            'importance' => NotificationImportance::HIGH,
            'url' => '/chat/'.$conversation->getUuid(),
            'conversation' => $conversation,
        ]);
        NotificationFactory::createOne(['title' => 'Not mine']);

        $data = $this->api($this->client, 'GET', '/api/web/notifications');

        self::assertResponseIsSuccessful();
        self::assertSame(['Briefing failed', 'Old'], array_column($data['notifications'], 'title'));
        self::assertFalse($data['has_more']);
        self::assertSame(1, $data['unread']);
        $first = $data['notifications'][0];
        self::assertSame('task_failure', $first['kind']);
        self::assertSame('high', $first['importance']);
        self::assertSame('The model gave no answer.', $first['body']);
        self::assertSame('/chat/'.$conversation->getUuid(), $first['url']);
        self::assertSame((string) $conversation->getUuid(), $first['conversation_uuid']);
        self::assertFalse($first['read']);
        self::assertTrue($data['notifications'][1]['read']);
        self::assertNull($data['notifications'][1]['conversation_uuid']);
    }

    public function testTheListPaginatesWithACursorAndFiltersUnread(): void
    {
        $user = $this->signIn();
        NotificationFactory::createMany(31, ['owner' => $user, 'readAt' => new \DateTimeImmutable()]);
        NotificationFactory::createOne(['owner' => $user, 'title' => 'Unread']);

        $first = $this->api($this->client, 'GET', '/api/web/notifications');
        self::assertCount(30, $first['notifications']);
        self::assertTrue($first['has_more']);

        $second = $this->api($this->client, 'GET', '/api/web/notifications?before='.$first['notifications'][29]['id']);
        self::assertCount(2, $second['notifications']);
        self::assertFalse($second['has_more']);
        self::assertSame([], array_intersect(array_column($first['notifications'], 'id'), array_column($second['notifications'], 'id')));

        $unread = $this->api($this->client, 'GET', '/api/web/notifications?unread=1');
        self::assertSame(['Unread'], array_column($unread['notifications'], 'title'));
    }

    public function testTheSessionCarriesTheUnreadCount(): void
    {
        $user = $this->signIn();
        NotificationFactory::createMany(2, ['owner' => $user]);
        NotificationFactory::createOne(['owner' => $user, 'readAt' => new \DateTimeImmutable()]);
        NotificationFactory::createOne();

        $data = $this->api($this->client, 'GET', '/api/web/me');

        self::assertSame(2, $data['notifications_unread']);
    }

    public function testReadMarksTheNotificationAndItsConversation(): void
    {
        $user = $this->signIn();
        $conversation = $this->unreadConversation($user);
        $notification = NotificationFactory::createOne(['owner' => $user, 'conversation' => $conversation]);
        $events = $this->events();
        $events->expects(self::once())->method('notification');
        $events->expects(self::once())->method('conversationActivity')->with(self::anything(), false);

        $this->api($this->client, 'POST', '/api/web/notifications/'.$notification->getId().'/read');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->notifications()->countUnreadByOwner($user));
        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());
        self::assertFalse($detail['unread']);
    }

    public function testAScheduledTaskCountsOnceOnTheAppIconAndTwiceInTheViews(): void
    {
        $user = $this->signIn();
        $conversation = $this->unreadConversation($user);
        NotificationFactory::createOne(['owner' => $user, 'conversation' => $conversation]);

        $session = $this->api($this->client, 'GET', '/api/web/me');
        $list = $this->api($this->client, 'GET', '/api/web/conversations');

        self::assertSame(1, $session['notifications_unread']);
        self::assertSame(1, $session['badge_count']);
        self::assertSame(1, $list['unread_total']);
        self::assertSame(1, $list['badge']);
    }

    public function testReadingTwicePublishesNothingTheSecondTime(): void
    {
        $user = $this->signIn();
        $notification = NotificationFactory::createOne(['owner' => $user, 'readAt' => new \DateTimeImmutable()]);
        $events = $this->events();
        $events->expects(self::never())->method('notification');
        $events->expects(self::never())->method('conversationActivity');

        $this->api($this->client, 'POST', '/api/web/notifications/'.$notification->getId().'/read');

        self::assertResponseStatusCodeSame(204);
    }

    public function testReadAllMarksEveryNotificationAndTheirConversations(): void
    {
        $user = $this->signIn();
        $conversation = $this->unreadConversation($user);
        NotificationFactory::createMany(2, ['owner' => $user, 'conversation' => $conversation]);
        NotificationFactory::createOne(['owner' => $user]);
        $other = NotificationFactory::createOne();
        $events = $this->events();
        $events->expects(self::once())->method('notification');
        $events->expects(self::once())->method('conversationActivity');

        $this->api($this->client, 'POST', '/api/web/notifications/read-all');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->notifications()->countUnreadByOwner($user));
        self::assertSame(1, $this->notifications()->countUnreadByOwner($other->getOwner()));
        $detail = $this->api($this->client, 'GET', '/api/web/conversations/'.$conversation->getUuid());
        self::assertFalse($detail['unread']);
    }

    public function testReadAllOnAnEmptyInboxPublishesNothing(): void
    {
        $this->signIn();
        $events = $this->events();
        $events->expects(self::never())->method('notification');

        $this->api($this->client, 'POST', '/api/web/notifications/read-all');

        self::assertResponseStatusCodeSame(204);
    }

    public function testReadingTheConversationReadsItsNotifications(): void
    {
        $user = $this->signIn();
        $conversation = $this->unreadConversation($user);
        NotificationFactory::createOne(['owner' => $user, 'conversation' => $conversation]);
        NotificationFactory::createOne(['owner' => $user, 'title' => 'Elsewhere']);
        $events = $this->events();
        $events->expects(self::once())->method('notification');

        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/read');
        $this->api($this->client, 'POST', '/api/web/conversations/'.$conversation->getUuid().'/read');

        self::assertResponseStatusCodeSame(204);
        $unread = $this->api($this->client, 'GET', '/api/web/notifications?unread=1');
        self::assertSame(['Elsewhere'], array_column($unread['notifications'], 'title'));
    }

    public function testDeleteRemovesTheNotification(): void
    {
        $user = $this->signIn();
        $notification = NotificationFactory::createOne(['owner' => $user]);
        $id = $notification->getId();
        $events = $this->events();
        $events->expects(self::once())->method('notification');

        $this->api($this->client, 'DELETE', '/api/web/notifications/'.$id);

        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->notifications()->find($id));
    }

    #[DataProvider('foreignRoutes')]
    public function testSomeoneElsesNotificationIsRefused(string $method, string $suffix): void
    {
        $this->signIn();
        $notification = NotificationFactory::createOne();

        $this->api($this->client, $method, '/api/web/notifications/'.$notification->getId().$suffix);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->notifications()->countUnreadByOwner($notification->getOwner()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignRoutes(): iterable
    {
        yield 'read' => ['POST', '/read'];
        yield 'delete' => ['DELETE', ''];
    }

    public function testThePurgeOnlyDeletesWhatIsOlderThanTheThreshold(): void
    {
        $user = UserFactory::createOne();
        NotificationFactory::createOne(['owner' => $user, 'title' => 'Old', 'createdAt' => new \DateTimeImmutable('-91 days')]);
        NotificationFactory::createOne(['owner' => $user, 'title' => 'Recent', 'createdAt' => new \DateTimeImmutable('-89 days')]);

        self::assertSame(1, $this->notifications()->deleteOlderThan(new \DateTimeImmutable('-90 days')));

        self::assertSame(['Recent'], array_map(static fn (Notification $n): string => $n->getTitle(), $this->notifications()->findPage($user, false, null, 10)));
    }

    private function signIn(): User
    {
        $user = UserFactory::createOne();
        $this->client->loginUser($user);

        return $user;
    }

    private function unreadConversation(User $owner): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-1 hour'));
        $conversation->markActivity();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertTrue($conversation->isUnread());

        return $conversation;
    }

    private function events(): UserEventPublisher&MockObject
    {
        $events = $this->createMock(UserEventPublisher::class);
        self::getContainer()->set(UserEventPublisher::class, $events);

        return $events;
    }

    private function notifications(): NotificationRepository
    {
        return self::getContainer()->get(NotificationRepository::class);
    }
}
