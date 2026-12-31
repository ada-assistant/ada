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

namespace App\Tests\MessageHandler;

use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Mercure\UserEventPublisher;
use App\Message\PurgeTerminalConversations;
use App\MessageHandler\PurgeTerminalConversationsHandler;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeTerminalConversationsHandlerTest extends KernelTestCase
{
    public function testDeletesTheTerminalConversationsNobodyWentBackToAndTellsOnlyABrowserThatSawThem(): void
    {
        $user = UserFactory::createOne();
        $old = $this->terminal($user, '-31 days');
        $shared = $this->terminal($user, '-31 days', true);
        $recent = $this->terminal($user, '-29 days');
        $web = ConversationFactory::createOne(['owner' => $user]);
        $web->markActivity(new \DateTimeImmutable('-90 days'));
        $this->em()->flush();
        [$oldId, $sharedId, $recentId, $webId] = [$old->getId(), $shared->getId(), $recent->getId(), $web->getId()];
        $publisher = $this->createMock(UserEventPublisher::class);
        $publisher->expects(self::once())->method('conversationRemoved')->with($sharedId, self::anything());

        $this->handler($publisher, 30)(new PurgeTerminalConversations());

        $this->em()->clear();
        $left = array_map(static fn (Conversation $c): ?int => $c->getId(), $this->em()->getRepository(Conversation::class)->findBy([], ['id' => 'ASC']));
        self::assertSame([$recentId, $webId], $left);
        self::assertNotContains($oldId, $left);
    }

    public function testARetentionBelowOneDayIsReadAsOneDay(): void
    {
        $user = UserFactory::createOne();
        $today = $this->terminal($user, '-2 hours');
        $this->em()->flush();

        $this->handler($this->createStub(UserEventPublisher::class), 0)(new PurgeTerminalConversations());

        self::assertNotNull($this->em()->find(Conversation::class, $today->getId()));
    }

    private function terminal(object $user, string $lastActivity, bool $webVisible = false): Conversation
    {
        $conversation = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'webVisible' => $webVisible]);
        ChatMessageFactory::createOne(['conversation' => $conversation]);
        $conversation->markActivity(new \DateTimeImmutable($lastActivity));

        return $conversation;
    }

    private function handler(UserEventPublisher $publisher, int $retentionDays): PurgeTerminalConversationsHandler
    {
        return new PurgeTerminalConversationsHandler(self::getContainer()->get(ConversationRepository::class), $this->em(), $publisher, new MockClock(), new NullLogger(), $retentionDays);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
