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

namespace App\Tests\Memory;

use App\Entity\Conversation;
use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\UserFactory;
use App\Memory\Extraction;
use App\Memory\LabelledFact;
use App\Memory\MemoryFiler;
use App\Memory\MemoryLlm;
use App\Memory\MemoryMaintenanceRunner;
use App\Memory\TranscriptRenderer;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The regression a unit test with a mocked EntityManager cannot see: the consolidation mark is
 * written out of band because the runner also mutates the entity (consolidatedUntilId), and any
 * flush() later in the same pass would rewrite it through the ORM — undoing the whole point of the
 * bypass. This also pins down that the pass never touches $lastActivityAt: nightly consolidation is
 * invisible to the user and must never mark a conversation unread.
 */
#[ResetDatabase]
final class MemoryMaintenanceRunnerPersistenceTest extends KernelTestCase
{
    public function testALaterFlushInTheSamePassDoesNotFlagTheConversationUnread(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $conversationRepository = self::getContainer()->get(ConversationRepository::class);

        $user = UserFactory::createOne();
        $conversation = ConversationFactory::createOne(['owner' => $user]);
        $message = ChatMessageFactory::createOne([
            'conversation' => $conversation,
            'content' => str_repeat('a', 400),
        ]);

        $conversationId = (int) $conversation->getId();

        // read an hour after the last activity — the state the pass must leave untouched. Stamped
        // out of band and a whole hour apart because the column has second granularity: a same-second
        // lastActivityAt would compare as "read" even when the bug fires.
        $entityManager->createQuery(
            \sprintf('UPDATE %s c SET c.lastActivityAt = :lastActivityAt, c.lastReadAt = :lastReadAt WHERE c.id = :id', Conversation::class),
        )
            ->setParameter('lastActivityAt', new \DateTimeImmutable('-2 hours'))
            ->setParameter('lastReadAt', new \DateTimeImmutable('-1 hour'))
            ->setParameter('id', $conversationId)
            ->execute();
        $entityManager->clear();

        $llm = $this->createStub(MemoryLlm::class);
        $llm->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('The user drinks tea.', 'Famille')]));

        $userId = (int) $user->getId();

        // stands in for the theme filer, which persists a theme and flushes right after the
        // batch is stamped — a following batch's flush() is the other way in. It has to persist
        // something and not merely flush: an insertion is what makes the UnitOfWork walk the whole
        // association graph, and that walk is where a detached conversation blows up.
        $filer = $this->createStub(MemoryFiler::class);
        $filer->method('file')->willReturnCallback(
            static function () use ($entityManager, $userId): array {
                $owner = $entityManager->find(User::class, $userId);
                \assert($owner instanceof User);

                $theme = (new MemoryTheme())->setOwner($owner)->setName('Work');
                $theme->addFact((new MemoryFact())->setContent('Drinks tea'));
                $entityManager->persist($theme);
                $entityManager->flush();

                return ['filed' => 0, 'themes' => 1, 'calls' => 1, 'summaries' => 0];
            },
        );

        $runner = new MemoryMaintenanceRunner(
            self::getContainer()->get(UserRepository::class),
            $conversationRepository,
            self::getContainer()->get(ChatMessageRepository::class),
            $llm,
            new TranscriptRenderer(),
            $filer,
            $entityManager,
        );

        $report = $runner->run($user);

        // run() swallows a per-user failure, so a broken pass shows up here as a zero rather than
        // as an exception — say what a zero means, or the next reader chases the wrong thing
        self::assertSame(1, $report['conversations'], 'the pass failed; check the "Memory maintenance failed for a user" log');
        self::assertSame(1, $report['memories']);

        $entityManager->clear();
        $reloaded = $conversationRepository->find($conversationId);

        self::assertNotNull($reloaded);
        self::assertSame((int) $message->getId(), $reloaded->getConsolidatedUntilId());
        self::assertFalse($reloaded->isUnread());
        self::assertSame(
            (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H'),
            $reloaded->getLastActivityAt()?->format('Y-m-d H'),
        );
    }
}
