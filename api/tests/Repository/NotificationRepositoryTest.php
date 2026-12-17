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

namespace App\Tests\Repository;

use App\Entity\Conversation;
use App\Entity\User;
use App\Factory\ConversationFactory;
use App\Factory\NotificationFactory;
use App\Factory\UserFactory;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[Group('postgres')]
final class NotificationRepositoryTest extends KernelTestCase
{
    private NotificationRepository $repository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->repository = self::getContainer()->get(NotificationRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testNothingUnreadCountsForNothing(): void
    {
        self::assertSame(0, $this->repository->countAttentionByOwner(UserFactory::createOne()));
    }

    public function testAnUnreadConversationAndItsNotificationAreOneSubject(): void
    {
        $user = UserFactory::createOne();
        $conversation = $this->unreadConversation($user);
        NotificationFactory::createOne(['owner' => $user, 'conversation' => $conversation]);

        self::assertSame(1, $this->repository->countAttentionByOwner($user));
    }

    public function testSeveralNotificationsOfOneConversationAreOneSubject(): void
    {
        $user = UserFactory::createOne();
        $conversation = $this->unreadConversation($user);
        NotificationFactory::createMany(3, ['owner' => $user, 'conversation' => $conversation]);

        self::assertSame(1, $this->repository->countAttentionByOwner($user));
    }

    public function testAnUnreadConversationWithoutNotificationStillCounts(): void
    {
        $user = UserFactory::createOne();
        $this->unreadConversation($user);

        self::assertSame(1, $this->repository->countAttentionByOwner($user));
    }

    public function testANotificationWithoutConversationIsASubjectOfItsOwn(): void
    {
        $user = UserFactory::createOne();
        $this->unreadConversation($user);
        NotificationFactory::createOne(['owner' => $user]);

        self::assertSame(2, $this->repository->countAttentionByOwner($user));
    }

    public function testAReadNotificationCountsForNothing(): void
    {
        $user = UserFactory::createOne();
        NotificationFactory::createOne(['owner' => $user, 'readAt' => new \DateTimeImmutable()]);

        self::assertSame(0, $this->repository->countAttentionByOwner($user));
    }

    public function testAnArchivedConversationCountsWhileItsNotificationIsUnread(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user, 'archivedAt' => new \DateTimeImmutable()]);
        NotificationFactory::createOne(['owner' => $user, 'conversation' => $conversation]);

        self::assertSame(1, $this->repository->countAttentionByOwner($user));
    }

    public function testAnArchivedUnreadConversationWithoutNotificationIsLeftOut(): void
    {
        $user = UserFactory::createOne();
        $this->unreadConversation($user, archived: true);

        self::assertSame(0, $this->repository->countAttentionByOwner($user));
    }

    public function testAnotherOwnersSubjectsAreIgnored(): void
    {
        $user = UserFactory::createOne();
        $other = UserFactory::createOne();
        $conversation = $this->unreadConversation($other);
        NotificationFactory::createOne(['owner' => $other, 'conversation' => $conversation]);
        NotificationFactory::createOne(['owner' => $other]);

        self::assertSame(0, $this->repository->countAttentionByOwner($user));
    }

    private function unreadConversation(User $owner, bool $archived = false): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-1 hour'));
        $conversation->markActivity(new \DateTimeImmutable('-1 minute'));
        // after the activity, which would bring it back from the shelf
        $conversation->setArchivedAt($archived ? new \DateTimeImmutable() : null);
        $this->entityManager->flush();

        return $conversation;
    }
}
