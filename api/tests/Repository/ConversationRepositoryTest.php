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

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ProjectFactory;
use App\Factory\UserFactory;
use App\Repository\ConversationRepository;
use App\Repository\NotificationRepository;
use App\Repository\ProjectRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Database-level coverage for the consolidation query. Its predecessor had none, which is how it
 * could select nothing every night for weeks without a single test going red.
 */
#[ResetDatabase]
final class ConversationRepositoryTest extends KernelTestCase
{
    private ConversationRepository $repository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->repository = self::getContainer()->get(ConversationRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testSelectsConversationWithNoWatermark(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation]);

        $results = $this->repository->findConsolidationCandidates($user, 20, 1);

        self::assertCount(1, $results);
        self::assertSame($conversation->getId(), $results[0]->getId());
    }

    public function testExcludesConversationAlreadyReadToTheEnd(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation]);

        $conversation->setConsolidatedUntilId((int) $message->getId());
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testIgnoringTheMarksSelectsAConversationAlreadyReadToTheEnd(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation]);

        $conversation->setConsolidatedUntilId((int) $message->getId());
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
        self::assertCount(1, $this->repository->findConsolidationCandidates($user, 20, 1, true));
    }

    public function testSelectsConversationWithMessagesPastTheWatermark(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $first = ChatMessageFactory::createOne(['conversation' => $conversation]);
        ChatMessageFactory::createOne(['conversation' => $conversation]);

        $conversation->setConsolidatedUntilId((int) $first->getId());
        $this->entityManager->flush();

        self::assertCount(1, $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testExcludesScheduledChannels(): void
    {
        $user = UserFactory::createOne();
        $scheduled = ConversationFactory::new()->scheduled()->create(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $scheduled]);

        // a scheduled run persists no user row, so it can only ever yield NONE — and it grows daily
        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testExcludesTerminalConversations(): void
    {
        $user = UserFactory::createOne();
        $cli = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI]);
        ChatMessageFactory::createOne(['conversation' => $cli]);

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testADirectMessageIsMinedButASharedThreadNeverIs(): void
    {
        $user = UserFactory::createOne();
        $direct = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::DIRECT]);
        ChatMessageFactory::createOne(['conversation' => $direct]);
        // what colleagues say in a thread is not a fact about its owner
        $shared = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::SHARED]);
        ChatMessageFactory::createOne(['conversation' => $shared]);

        $candidates = $this->repository->findConsolidationCandidates($user, 20, 1);

        self::assertSame([$direct->getId()], array_map(static fn (Conversation $c): ?int => $c->getId(), $candidates));
        self::assertSame([$direct->getId()], array_map(static fn (Conversation $c): ?int => $c->getId(), $this->repository->findActiveSince($user, null, 20)));
    }

    public function testExcludesTemporaryConversations(): void
    {
        $user = UserFactory::createOne();
        $temporary = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        ChatMessageFactory::createOne(['conversation' => $temporary]);

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testATemporaryConversationIsInNoListAndHasNoBadge(): void
    {
        $user = UserFactory::createOne();
        $temporary = ConversationFactory::createOne(['owner' => $user, 'temporary' => true, 'title' => 'Roadmap']);
        $temporary->markRead();
        $temporary->markActivity(new \DateTimeImmutable('+1 minute'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame([], $this->repository->searchByOwner($user, type: null));
        self::assertSame([], $this->repository->searchByOwner($user, 'roadmap', type: null));
        self::assertSame(0, $this->repository->countUnreadByOwner($user));
    }

    public function testATerminalConversationIsInNoListAndHasNoBadgeUntilItsOwnerSharesIt(): void
    {
        $user = UserFactory::createOne();
        $project = ProjectFactory::createOne(['owner' => $user]);
        $terminal = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'title' => 'Parser', 'project' => $project]);
        $terminal->markRead();
        $terminal->markActivity(new \DateTimeImmutable('+1 minute'));
        $this->entityManager->flush();
        $uuid = (string) $terminal->getUuid();
        $projects = self::getContainer()->get(ProjectRepository::class);

        self::assertSame([], $this->repository->searchByOwner($user, type: null));
        self::assertSame([], $this->repository->searchByOwner($user, 'parser', type: null));
        self::assertSame(0, $this->repository->countByOwner($user, '', false));
        self::assertSame(0, $this->repository->countUnreadByOwner($user));
        self::assertSame([], $this->repository->findByOwnerAndUuids($user, [$uuid]));
        self::assertSame([], $this->repository->findByProject($project));
        self::assertNull($this->repository->findLastActivityAt($project));
        self::assertSame(0, $projects->findByOwnerWithActivity($user)[0]['conversationCount']);
        self::assertSame(0, self::getContainer()->get(NotificationRepository::class)->countAttentionByOwner($user));

        $terminal->setWebVisible(true);
        $this->entityManager->flush();

        self::assertCount(1, $this->repository->searchByOwner($user, 'parser', type: null));
        self::assertSame(1, $this->repository->countUnreadByOwner($user));
        self::assertCount(1, $this->repository->findByOwnerAndUuids($user, [$uuid]));
        self::assertCount(1, $this->repository->findByProject($project));
        self::assertSame(1, $projects->findByOwnerWithActivity($user)[0]['conversationCount']);
        self::assertSame(1, self::getContainer()->get(NotificationRepository::class)->countAttentionByOwner($user));
    }

    public function testFindsTheTerminalConversationsPastTheThresholdSharedOrNot(): void
    {
        $user = UserFactory::createOne();
        $old = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI]);
        $old->markActivity(new \DateTimeImmutable('-31 days'));
        $shared = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI, 'webVisible' => true]);
        $shared->markActivity(new \DateTimeImmutable('-40 days'));
        $recent = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI]);
        $recent->markActivity(new \DateTimeImmutable('-29 days'));
        $web = ConversationFactory::createOne(['owner' => $user]);
        $web->markActivity(new \DateTimeImmutable('-90 days'));
        $this->entityManager->flush();

        $found = $this->repository->findExpiredTerminal(new \DateTimeImmutable('-30 days'), 10);

        self::assertSame([$old->getId(), $shared->getId()], array_map(static fn (Conversation $c): ?int => $c->getId(), $found));
    }

    public function testFindsOnlyTheTemporaryConversationsPastTheThreshold(): void
    {
        $user = UserFactory::createOne();
        $expired = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $expired->markActivity(new \DateTimeImmutable('-25 hours'));
        $fresh = ConversationFactory::createOne(['owner' => $user, 'temporary' => true]);
        $fresh->markActivity(new \DateTimeImmutable('-23 hours'));
        $ordinary = ConversationFactory::createOne(['owner' => $user]);
        $ordinary->markActivity(new \DateTimeImmutable('-3 days'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $found = $this->repository->findExpiredTemporary(new \DateTimeImmutable('-24 hours'), 10);

        self::assertSame([$expired->getId()], array_map(static fn (Conversation $c): ?int => $c->getId(), $found));
    }

    public function testIgnoresErroredMessages(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::new()->errored()->create(['conversation' => $conversation]);

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testExcludesAnotherOwnersConversation(): void
    {
        $user = UserFactory::createOne();
        $other = ConversationFactory::createOne();
        ChatMessageFactory::createOne(['conversation' => $other]);

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 1));
    }

    public function testRespectsTheLimit(): void
    {
        $user = UserFactory::createOne();
        for ($i = 0; $i < 3; ++$i) {
            $conversation = ConversationFactory::createOne(['owner' => $user]);
            ChatMessageFactory::createOne(['conversation' => $conversation]);
        }

        self::assertCount(2, $this->repository->findConsolidationCandidates($user, 2, 1));
    }

    public function testExcludesConversationsWithTooLittleNewText(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'thanks']);

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 200));
    }

    public function testThinOldConversationsDoNotStarveTheRecentOnes(): void
    {
        $user = UserFactory::createOne();
        foreach ([2, 1] as $daysAgo) {
            $thin = ConversationFactory::createOne(['owner' => $user]);
            $thin->markActivity(new \DateTimeImmutable("-{$daysAgo} days"));
            ChatMessageFactory::createOne(['conversation' => $thin, 'content' => 'thanks']);
        }
        $rich = ConversationFactory::createOne(['owner' => $user]);
        ChatMessageFactory::createOne(['conversation' => $rich, 'content' => str_repeat('a', 300)]);
        $this->entityManager->flush();

        $results = $this->repository->findConsolidationCandidates($user, 2, 200);

        self::assertCount(1, $results);
        self::assertSame($rich->getId(), $results[0]->getId());
    }

    public function testTheThresholdCountsOnlyTextPastTheWatermarkAndSkipsErrors(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $old = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => str_repeat('a', 500)]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'ok']);
        ChatMessageFactory::new()->errored()->create(['conversation' => $conversation, 'content' => str_repeat('b', 500)]);

        $conversation->setConsolidatedUntilId((int) $old->getId());
        $this->entityManager->flush();

        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 200));
    }

    public function testResettingTheMarksMakesMinedConversationsCandidatesAgain(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => str_repeat('a', 300)]);
        $cli = ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI]);
        $conversation->setConsolidatedUntilId((int) $message->getId());
        $cli->setConsolidatedUntilId(5);
        $this->entityManager->flush();
        self::assertSame([], $this->repository->findConsolidationCandidates($user, 20, 200));

        self::assertSame(1, $this->repository->resetConsolidationMarks($user));

        $this->entityManager->clear();
        self::assertCount(1, $this->repository->findConsolidationCandidates($user, 20, 200));
    }

    // -------------------------------------------------------------------------
    // Sidebar search
    // -------------------------------------------------------------------------

    public function testSearchMatchesTheConversationTitle(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Roadmap for Q3']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Grocery list']);

        $results = $this->repository->searchByOwner($user, 'roadmap');

        self::assertCount(1, $results);
        self::assertSame('Roadmap for Q3', $results[0]->getTitle());
    }

    public function testSearchReachesIntoMessageBodies(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'Untitled']);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'the mitochondria is the powerhouse']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Something else']);

        $results = $this->repository->searchByOwner($user, 'mitochondria');

        self::assertCount(1, $results);
        self::assertSame($conversation->getId(), $results[0]->getId());
    }

    public function testSearchIsCaseInsensitive(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Budget FORECAST']);

        // ASCII only: SQLite's LOWER() leaves accented letters alone
        self::assertCount(1, $this->repository->searchByOwner($user, 'forecast'));
    }

    public function testSearchTreatsWildcardsAsLiteralCharacters(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Discount 50% off']);
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Nothing to see']);

        // an unescaped % would match every row
        self::assertCount(1, $this->repository->searchByOwner($user, '50%'));
    }

    public function testSearchIgnoresErroredMessages(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user, 'title' => 'Untitled']);
        ChatMessageFactory::new()->errored()->create(['conversation' => $conversation, 'content' => 'quantum entanglement']);

        self::assertCount(0, $this->repository->searchByOwner($user, 'quantum'));
    }

    public function testSearchSpansFavouritesWhileTheDefaultListDoesNot(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createOne(['owner' => $user, 'title' => 'Pinned notes', 'favorite' => true]);

        // the sidebar renders favourites in their own section, so findByOwner() must skip them
        self::assertCount(0, $this->repository->findByOwner($user));
        self::assertCount(1, $this->repository->searchByOwner($user, 'pinned'));
    }

    public function testSearchByOwnerWithNullTypeSpansChatAndScheduled(): void
    {
        $user = UserFactory::createOne();
        $chat = ConversationFactory::createOne(['owner' => $user, 'title' => 'Chat one']);
        $scheduled = ConversationFactory::new()->scheduled()->create(['owner' => $user, 'title' => 'Scheduled one']);
        $chat->markActivity(new \DateTimeImmutable('-1 hour'));
        $scheduled->markActivity(new \DateTimeImmutable());
        $this->entityManager->flush();

        // the default (unspecified type) still restricts to chat — the sidebar's "Recents" list is
        // the one caller that opts into type: null, to mix both into a single, activity-sorted feed
        self::assertCount(1, $this->repository->searchByOwner($user));

        $mixed = $this->repository->searchByOwner($user, type: null);
        self::assertCount(2, $mixed);
        self::assertSame($scheduled->getId(), $mixed[0]->getId());
        self::assertSame($chat->getId(), $mixed[1]->getId());
    }

    public function testSearchExcludesAnotherOwnersConversation(): void
    {
        $user = UserFactory::createOne();
        $other = UserFactory::createOne(['email' => 'other@example.com']);
        ConversationFactory::createOne(['owner' => $other, 'title' => 'Roadmap for Q3']);

        self::assertCount(0, $this->repository->searchByOwner($user, 'roadmap'));
    }

    public function testPaginationWalksTheWholeHistory(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createMany(55, ['owner' => $user]);

        // the old hard-coded cap made everything past the 50th unreachable
        self::assertCount(50, $this->repository->searchByOwner($user));
        self::assertCount(5, $this->repository->searchByOwner($user, offset: 50));
        self::assertCount(55, $this->repository->searchByOwner($user, limit: 100));
    }

    public function testConsolidationMarkDoesNotCountAsActivity(): void
    {
        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne(['conversation' => $conversation]);

        // read state: lastReadAt after lastActivityAt, so isUnread() starts false and the
        // assertion below is actually exercising something
        $conversation->markActivity(new \DateTimeImmutable('-2 hours'));
        (new \ReflectionProperty(Conversation::class, 'lastReadAt'))->setValue($conversation, new \DateTimeImmutable('-1 hour'));
        $this->entityManager->flush();
        $before = $conversation->getLastActivityAt();

        $this->repository->persistConsolidationMark((int) $conversation->getId(), (int) $message->getId());

        // the entity is left untouched on purpose: a mutated one stays dirty and the next flush of
        // the pass writes it back through the ORM, undoing the whole point of the bypass
        self::assertNull($conversation->getConsolidatedUntilId());

        $this->entityManager->clear();
        $reloaded = $this->repository->find($conversation->getId());

        self::assertNotNull($reloaded);
        self::assertNotNull($before);
        // updatedAt is free to move (TimestampableTrait re-stamps it on any flush) — what matters
        // is that lastActivityAt, the field isUnread() and "Recents" actually key off, does not
        self::assertSame($before->format('Y-m-d H:i:s'), $reloaded->getLastActivityAt()?->format('Y-m-d H:i:s'));
        self::assertFalse($reloaded->isUnread());
        self::assertSame((int) $message->getId(), $reloaded->getConsolidatedUntilId());
    }

    public function testAFoldIsWrittenOnlyFromTheWatermarkItStartedFrom(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
        $conversation->setContextTokens(9000);
        $this->entityManager->flush();
        $id = (int) $conversation->getId();

        self::assertTrue($this->repository->persistFold($id, null, 10, 'First fold.'));
        // a second fold that also started from "nothing folded yet" lost the race
        self::assertFalse($this->repository->persistFold($id, null, 6, 'Late fold.'));
        self::assertFalse($this->repository->persistFold($id, 4, 12, 'Wrong base.'));
        self::assertTrue($this->repository->persistFold($id, 10, 20, 'Second fold.'));

        $this->entityManager->clear();
        $reloaded = $this->repository->find($id);

        self::assertNotNull($reloaded);
        self::assertSame('Second fold.', $reloaded->getSummary());
        self::assertSame(20, $reloaded->getSummarizedUntilId());
        self::assertNull($reloaded->getContextTokens());
    }

    public function testArchivedConversationsLeaveTheListsAndTheUnreadCount(): void
    {
        $user = UserFactory::createOne();
        ConversationFactory::createOne(['owner' => $user, 'title' => 'active']);
        $archived = ConversationFactory::createOne(['owner' => $user, 'title' => 'archived', 'archivedAt' => new \DateTimeImmutable()]);
        $archived->markRead();
        $this->entityManager->flush();
        // unread, but shelved: set after the flush so markActivity() does not bring it back
        $this->entityManager->getConnection()->executeStatement('UPDATE conversation SET last_activity_at = :at WHERE id = :id', ['at' => '2999-01-01 00:00:00', 'id' => $archived->getId()]);

        $titles = static fn (array $rows): array => array_map(static fn (Conversation $c): ?string => $c->getTitle(), $rows);

        self::assertSame(['active'], $titles($this->repository->searchByOwner($user)));
        self::assertSame(['archived'], $titles($this->repository->searchByOwner($user, archived: true)));
        self::assertCount(2, $this->repository->searchByOwner($user, archived: null));
        self::assertSame(1, $this->repository->countByOwner($user, '', false));
        self::assertSame(1, $this->repository->countByOwner($user, 'arch', true));
        self::assertSame(0, $this->repository->countUnreadByOwner($user));
    }

    public function testArchivingDoesNotRestampTheConversation(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
        $updatedAt = $conversation->getUpdatedAt()?->format('Y-m-d H:i:s');

        $conversation->setArchivedAt(new \DateTimeImmutable());
        $this->repository->persistArchiveMark($conversation);
        $this->entityManager->clear();

        $reloaded = $this->repository->find($conversation->getId());
        self::assertTrue($reloaded->isArchived());
        self::assertSame($updatedAt, $reloaded->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }

    public function testNewActivityBringsAnArchivedConversationBack(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne(), 'archivedAt' => new \DateTimeImmutable()]);

        self::assertTrue($conversation->markActivity());
        self::assertFalse($conversation->markActivity(), 'only the call that unarchived says so');
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertFalse($this->repository->find($conversation->getId())->isArchived());
    }

    public function testRenamingAConversationDoesNotBumpItInRecents(): void
    {
        $user = UserFactory::createOne();
        $oldest = ConversationFactory::createOne(['owner' => $user]);
        $oldest->markActivity(new \DateTimeImmutable('-2 hours'));
        $middle = ConversationFactory::createOne(['owner' => $user]);
        $middle->markActivity(new \DateTimeImmutable('-1 hour'));
        $newest = ConversationFactory::createOne(['owner' => $user]);
        $newest->markActivity(new \DateTimeImmutable('-30 minutes'));
        $this->entityManager->flush();

        // renaming dirties the entity, which still re-stamps updatedAt via #[ORM\PreUpdate] — that
        // column no longer drives the ordering, so it must not move the conversation
        $oldest->setTitle('Renamed while old');
        $this->entityManager->flush();
        $this->entityManager->clear();

        $results = $this->repository->searchByOwner($user, favorite: false);

        self::assertSame(
            [$newest->getId(), $middle->getId(), $oldest->getId()],
            array_map(static fn (Conversation $c): ?int => $c->getId(), $results),
        );
    }

    public function testFlushLockedWritesThePendingChangesOfTheConversation(): void
    {
        $conversation = ConversationFactory::createOne(['owner' => UserFactory::createOne()]);
        $id = (int) $conversation->getId();

        $message = (new ChatMessage())->setConversation($conversation)->setRole('assistant')->setContent('Hello');
        $this->entityManager->persist($message);
        $conversation->markActivity($message->getCreatedAt());
        $this->repository->flushLocked($id);
        $this->entityManager->clear();

        $reloaded = $this->repository->find($id);
        self::assertNotNull($reloaded);
        self::assertNotNull($message->getId());
        self::assertSame($message->getCreatedAt()->getTimestamp(), $reloaded->getLastActivityAt()?->getTimestamp());
    }
}
