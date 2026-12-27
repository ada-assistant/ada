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
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\UserFactory;
use App\Repository\ChatMessageRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ChatMessageRepositoryTest extends KernelTestCase
{
    public function testFindRecentForDisplayPagesBackwardsFromAnId(): void
    {
        $conversation = ConversationFactory::createOne();
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[] = (int) ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'm'.$i])->getId();
        }

        $repository = self::getContainer()->get(ChatMessageRepository::class);

        $latest = $repository->findRecentForDisplay($conversation, 2);
        self::assertSame([$ids[3], $ids[4]], array_map(static fn ($m) => $m->getId(), $latest));

        $older = $repository->findRecentForDisplay($conversation, 2, $ids[3]);
        self::assertSame([$ids[1], $ids[2]], array_map(static fn ($m) => $m->getId(), $older));

        self::assertSame([], $repository->findRecentForDisplay($conversation, 2, $ids[0]));
    }

    public function testTheReplayLengthCountsTheTextAndTheToolRoundsAfterTheWatermark(): void
    {
        $conversation = ConversationFactory::createOne();
        $first = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => str_repeat('a', 10)]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => str_repeat('b', 20), 'toolRounds' => str_repeat('r', 300)]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => str_repeat('c', 5)]);
        ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'an error', 'error' => true, 'toolRounds' => str_repeat('r', 999)]);
        ChatMessageFactory::createOne(['content' => 'another conversation', 'toolRounds' => str_repeat('r', 999)]);

        $repository = self::getContainer()->get(ChatMessageRepository::class);

        self::assertSame(335, $repository->sumReplayLengthAfterId($conversation, 0));
        self::assertSame(325, $repository->sumReplayLengthAfterId($conversation, (int) $first->getId()));
        self::assertSame(0, $repository->sumReplayLengthAfterId(ConversationFactory::createOne(), 0));
    }

    public function testPagesFollowTheCursorEvenWhenDatesDisagreeWithIds(): void
    {
        $conversation = ConversationFactory::createOne();
        $messages = [];
        foreach (range(1, 4) as $i) {
            $messages[] = ChatMessageFactory::createOne(['conversation' => $conversation, 'content' => 'm'.$i]);
        }
        // the clock went backwards: the highest id carries the oldest date
        $createdAt = new \ReflectionProperty(ChatMessage::class, 'createdAt');
        foreach ($messages as $i => $message) {
            $createdAt->setValue($message, new \DateTimeImmutable('-'.($i + 1).' hours'));
        }
        self::getContainer()->get('doctrine')->getManager()->flush();

        $repository = self::getContainer()->get(ChatMessageRepository::class);
        $ids = array_map(static fn ($m) => (int) $m->getId(), $messages);

        $latest = $repository->findRecentForDisplay($conversation, 2);
        self::assertSame([$ids[2], $ids[3]], array_map(static fn ($m) => $m->getId(), $latest));

        $older = $repository->findRecentForDisplay($conversation, 2, $ids[2]);
        self::assertSame([$ids[0], $ids[1]], array_map(static fn ($m) => $m->getId(), $older));
    }

    public function testFindAwaitingReplyIdsKeepsTheConversationsWhoseLastMessageIsTheUsers(): void
    {
        $waiting = ConversationFactory::createOne();
        ChatMessageFactory::new()->assistant()->create(['conversation' => $waiting]);
        ChatMessageFactory::createOne(['conversation' => $waiting]);
        $answered = ConversationFactory::createOne();
        ChatMessageFactory::createOne(['conversation' => $answered]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $answered]);
        $empty = ConversationFactory::createOne();
        $elsewhere = ConversationFactory::createOne();
        ChatMessageFactory::createOne(['conversation' => $elsewhere]);

        $repository = self::getContainer()->get(ChatMessageRepository::class);

        self::assertSame([$waiting->getId()], $repository->findAwaitingReplyIds([$waiting->getId(), $answered->getId(), $empty->getId()]));
        self::assertSame([], $repository->findAwaitingReplyIds([]));
    }

    public function testScheduledTaskStepsAreTheOnesNamingSources(): void
    {
        $owner = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        $task = ScheduledTaskFactory::createOne(['owner' => $owner, 'conversation' => $conversation]);
        $cited = [['tool' => 'feed_read', 'detail' => null, 'started_at' => 'now', 'ended_at' => null, 'ok' => true, 'sources' => [['type' => 'feed', 'id' => 7]]]];
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => $cited]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [['tool' => 'weather', 'detail' => null, 'started_at' => 'now', 'ended_at' => null, 'ok' => true]]]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation]);

        $rows = self::getContainer()->get(ChatMessageRepository::class)->findScheduledTaskSteps($owner, new \DateTimeImmutable('-1 hour'));

        self::assertCount(1, $rows);
        self::assertSame($task->getId(), $rows[0]['task_id']);
        self::assertSame($cited, $rows[0]['steps']);
    }
}
