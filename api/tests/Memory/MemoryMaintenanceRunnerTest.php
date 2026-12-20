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

use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\Memory;
use App\Entity\MemoryTheme;
use App\Entity\User;
use App\Enum\MemorySource;
use App\Enum\PrivacyLevel;
use App\Memory\Extraction;
use App\Memory\LabelledFact;
use App\Memory\MemoryFiler;
use App\Memory\MemoryLlm;
use App\Memory\MemoryMaintenanceGuard;
use App\Memory\MemoryMaintenanceRunner;
use App\Memory\TranscriptRenderer;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Repository\MemoryRepository;
use App\Repository\MemoryThemeRepository;
use App\Repository\UserRepository;
use App\Tests\Double\RecordingLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Unit tests for the daily memory maintenance pass.
 *
 * The runner mines raw conversation transcripts — not the working-memory summary, which most
 * conversations never produce — for genuinely new discrete facts. It is additive + deduped: it
 * never edits or removes an existing souvenir (filing the inbox is the filer's job).
 *
 * Key invariants under test:
 *  - a window under MIN_NEW_CHARS is skipped WITHOUT advancing the watermark;
 *  - the watermark lands on the last message actually served to the LLM, never further;
 *  - facts from one batch are fed to the next as dedupe context;
 *  - dry-run calls the LLM but writes nothing;
 *  - one user's failure does not abort the pass, a closed EntityManager does;
 *  - the filer runs for every user, extraction candidates or not.
 */
final class MemoryMaintenanceRunnerTest extends TestCase
{
    private static function makeMessage(int $id, string $role = 'user', string $content = 'hello', ?string $createdAt = null): ChatMessage
    {
        $message = (new ChatMessage())->setRole($role)->setContent($content);
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($message, $id);

        if (null !== $createdAt) {
            (new \ReflectionProperty(ChatMessage::class, 'createdAt'))->setValue($message, new \DateTimeImmutable($createdAt));
        }

        return $message;
    }

    /**
     * @return array{
     *     Stub&UserRepository,
     *     Stub&MemoryRepository,
     *     MockObject&ConversationRepository,
     *     Stub&ChatMessageRepository,
     *     MockObject&MemoryLlm,
     *     MockObject&MemoryFiler,
     *     MockObject&EntityManagerInterface
     * }
     */
    private function makeMocks(): array
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);

        $filer = $this->createMock(MemoryFiler::class);
        $filer->method('file')->willReturn(['filed' => 0, 'themes' => 0, 'calls' => 0, 'summaries' => 0]);

        return [
            $this->createStub(UserRepository::class),
            $this->createStub(MemoryRepository::class),
            // a mock, not a stub: the watermark now lives only in this call — the runner
            // deliberately leaves the entity untouched, so there is nothing else to assert on
            $this->createMock(ConversationRepository::class),
            $this->createStub(ChatMessageRepository::class),
            $this->createMock(MemoryLlm::class),
            $filer,
            $em,
        ];
    }

    private function makeRunner(
        UserRepository $userRepo,
        ConversationRepository $conversationRepo,
        ChatMessageRepository $chatMessageRepo,
        MemoryLlm $memoryLlm,
        MemoryFiler $filer,
        EntityManagerInterface $em,
        ?LoggerInterface $logger = null,
    ): MemoryMaintenanceRunner {
        return new MemoryMaintenanceRunner(
            $userRepo,
            $conversationRepo,
            $chatMessageRepo,
            $memoryLlm,
            new TranscriptRenderer(),
            $filer,
            $em,
            $logger,
        );
    }

    public function testProcessesNoUsers(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $llm->expects($this->never())->method('extractMemories');
        $em->expects($this->never())->method('persist');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(0, $report['users']);
        $this->assertSame(0, $report['memories']);
    }

    /**
     * Extraction may have nothing to do, but draining the inbox must still run: a user with no
     * candidate conversation and a full inbox used to be skipped entirely by the early return.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testTheFilerRunsEvenWithNoCandidateConversation(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, , $em] = $this->makeMocks();

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn(new User());
        $convRepo->method('findConsolidationCandidates')->willReturn([]);

        $llm->expects($this->never())->method('extractMemories');
        $em->expects($this->never())->method('persist');

        // a fresh mock, not the one from makeMocks(): the first willReturn() registered wins, so
        // its neutral report would mask this one
        $filer = $this->createMock(MemoryFiler::class);
        $filer->expects($this->once())->method('file')
            ->willReturn(['filed' => 7, 'themes' => 2, 'calls' => 3, 'summaries' => 0]);

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(1, $report['users']);
        $this->assertSame(0, $report['memories']);
        $this->assertSame(2, $report['themes']);
        $this->assertSame(7, $report['filed']);
        $this->assertSame(3, $report['filing_calls']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testExtractsAndPersistsNewFacts(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([
            self::makeMessage(1, 'user', str_repeat('a', 250), '2026-03-01 09:00:00'),
            self::makeMessage(2, 'assistant', str_repeat('b', 250), '2026-03-02 09:00:00'),
        ]);

        $llm->expects($this->once())->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact A', 'Famille'), new LabelledFact('Fact B', 'Famille')]));

        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $o) use (&$persisted): void {
            $persisted[] = $o;
        });

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(1, $report['users']);
        $this->assertSame(1, $report['conversations']);
        $this->assertSame(2, $report['memories']);

        $memories = array_values(array_filter($persisted, static fn (object $o): bool => $o instanceof Memory));
        $this->assertCount(2, $memories);
        $this->assertSame('Fact A', $memories[0]->getContent());
        $this->assertSame('Fact B', $memories[1]->getContent());
        $this->assertSame('Famille', $memories[0]->getTopic());
        // the day of the last message read, never the night the pass ran
        $this->assertSame('2026-03-02', $memories[0]->getObservedAt()?->format('Y-m-d'));
        $this->assertSame('2026-03-02', $memories[1]->getObservedAt()?->format('Y-m-d'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testMinedFactsAreAlwaysPrivateEvenFromAnExposedConversation(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);
        $conversation->markExposure(PrivacyLevel::PUBLIC);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(1, 'user', str_repeat('a', 250))]);
        $llm->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact A', 'Famille')]));

        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $o) use (&$persisted): void {
            $persisted[] = $o;
        });

        $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $memories = array_values(array_filter($persisted, static fn (object $o): bool => $o instanceof Memory));
        $this->assertCount(1, $memories);
        $this->assertSame(PrivacyLevel::PRIVATE, $memories[0]->getPrivacy());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNothingIsMinedForAPersonWhoSwitchedMemoryOffButTheWatermarkMovesOn(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = (new User())->setMemoryGeneration(false);
        $conversation = (new Conversation())->setOwner($user);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $msgRepo->method('findNonErrorAfterId')->willReturn([
            self::makeMessage(1, 'user', str_repeat('a', 250), '2026-03-01 09:00:00'),
            self::makeMessage(2, 'assistant', str_repeat('b', 250), '2026-03-02 09:00:00'),
        ]);

        $llm->expects($this->never())->method('extractMemories');
        $convRepo->expects($this->once())->method('persistConsolidationMark')->with($this->anything(), 2);

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(0, $report['conversations']);
        $this->assertSame(0, $report['memories']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSkipsThinWindowWithoutAdvancingTheWatermark(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        // "hi" / "hello" — real small talk, well under MIN_NEW_CHARS
        $msgRepo->method('sumContentLengthAfterId')->willReturn(12);

        $llm->expects($this->never())->method('extractMemories');
        // the content must remain available for the night the conversation grows
        $convRepo->expects($this->never())->method('persistConsolidationMark');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(1, $report['skipped']);
        $this->assertSame(0, $report['conversations']);
    }

    /**
     * A breakdown consumed nothing. Stamping the watermark anyway would mark these conversations as
     * mined while the model never read them, and nothing ever looks at them again.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testABrokenDownExtractionDoesNotAdvanceTheWatermark(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(4, 'user', str_repeat('a', 250))]);

        $llm->method('extractMemories')->willReturn(null);
        $em->expects($this->never())->method('flush');
        $convRepo->expects($this->never())->method('persistConsolidationMark');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        // the call is still counted — it was made and it cost tokens — but nothing is reported as
        // progress, so the table cannot claim conversations it did not mine
        $this->assertSame(1, $report['calls']);
        $this->assertSame(0, $report['conversations']);
        $this->assertSame(0, $report['memories']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testWatermarkStopsAtTheLastMessageActuallyServed(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 7);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(3_600);
        $msgRepo->method('findNonErrorAfterId')->willReturn([
            self::makeMessage(10, 'user', str_repeat('a', 1_200)),
            self::makeMessage(11, 'assistant', str_repeat('b', 1_200)),
            self::makeMessage(12, 'user', str_repeat('c', 1_200)),
        ]);
        $llm->method('extractMemories')->willReturn(Extraction::of([]));

        // three rows of 1,200 chars, capped per role at 800/150/800 = 1,750 against a 4,000 budget,
        // so all three fit — but the watermark must never run ahead of what was rendered
        $convRepo->expects($this->once())->method('persistConsolidationMark')
            ->with(7, 12);

        $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testDryRunCallsTheLlmButWritesNothing(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(3, 'user', str_repeat('a', 500))]);

        $llm->expects($this->once())->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact A', 'Famille')]));
        $em->expects($this->never())->method('persist');
        $em->expects($this->never())->method('flush');
        $convRepo->expects($this->never())->method('persistConsolidationMark');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run(null, true);

        $this->assertSame(1, $report['memories']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testOneUserFailureDoesNotAbortThePass(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $userRepo->method('findAllIds')->willReturn([1, 2]);
        $userRepo->method('find')->willReturn(new User());
        $convRepo->method('findConsolidationCandidates')->willReturnCallback(
            static function () use (&$calls): array {
                if (1 === ++$calls) {
                    throw new \RuntimeException('database is on fire');
                }

                return [];
            },
        );

        $logger = new RecordingLogger();
        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em, $logger)->run();

        $this->assertSame(2, $report['users']);

        // the Throwable itself, not its message: Sentry only builds a stack trace from an object
        $failure = $logger->at('error')[0];
        $this->assertInstanceOf(\RuntimeException::class, $failure['context']['exception']);
        $this->assertSame(1, $failure['context']['owner_id']);
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testStopsWhenTheEntityManagerIsClosed(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer] = $this->makeMocks();

        // a closed EM makes every subsequent flush() throw; carrying on would fake a completed pass
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(false);

        $userRepo->method('findAllIds')->willReturn([1, 2, 3]);
        $userRepo->method('find')->willReturn(new User());
        $convRepo->method('findConsolidationCandidates')->willThrowException(new \RuntimeException('closed'));

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(1, $report['users']);
    }

    /**
     * Batching three transcripts behind a "---" separator made the model reason about unrelated
     * exchanges at once, which is the opposite of the "what does this exchange as a whole show"
     * the prompt asks for.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEachConversationGetsItsOwnCall(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversations = [];
        foreach ([7, 8, 9] as $i => $id) {
            $conversation = (new Conversation())->setOwner($user);
            (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $id);
            $conversations[$i] = $conversation;
        }

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn($conversations);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(1, 'user', str_repeat('a', 400))]);

        $llm->expects($this->exactly(3))->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact', 'Famille')]));
        $convRepo->expects($this->exactly(3))->method('persistConsolidationMark');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(3, $report['calls']);
        $this->assertSame(3, $report['conversations']);
        $this->assertSame(3, $report['memories']);
    }

    /** @return list<Conversation> */
    private function candidates(User $user, int $count): array
    {
        $conversations = [];
        for ($i = 1; $i <= $count; ++$i) {
            $conversation = (new Conversation())->setOwner($user);
            (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, $i);
            $conversations[] = $conversation;
        }

        return $conversations;
    }

    public function testTheCallCapIsTheNightlyOneByDefaultAndCanBeRaised(): void
    {
        foreach ([[null, 5], [12, 12]] as [$maxCalls, $expected]) {
            [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();
            $user = new User();
            $userRepo->method('findAllIds')->willReturn([1]);
            $userRepo->method('find')->willReturn($user);
            $convRepo->method('findConsolidationCandidates')->willReturn($this->candidates($user, 15));
            $memRepo->method('findByOwner')->willReturn([]);
            $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
            $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(1, 'user', str_repeat('a', 400))]);
            $llm->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact', 'Famille')]));

            $runner = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em);
            $report = null === $maxCalls ? $runner->run() : $runner->run(maxCalls: $maxCalls);

            $this->assertSame($expected, $report['calls']);
        }
    }

    public function testAUserAlreadyBeingProcessedIsSkippedAndTheClaimIsAlwaysReleased(): void
    {
        $guard = new MemoryMaintenanceGuard(new ArrayAdapter());
        $guard->claim(1);

        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();
        $userRepo->method('findAllIds')->willReturn([1, 2]);
        $userRepo->method('find')->willReturn(new User());
        $convRepo->method('findConsolidationCandidates')->willThrowException(new \RuntimeException('boom'));

        $runner = new MemoryMaintenanceRunner(
            $userRepo,
            $convRepo,
            $msgRepo,
            $llm,
            new TranscriptRenderer(),
            $filer,
            $em,
            guard: $guard,
        );

        $report = $runner->run();

        // user 1 was busy; user 2 ran (and failed) and must not stay claimed
        $this->assertSame(1, $report['users']);
        $this->assertFalse($guard->claim(1), 'the other process still holds user 1');
        $this->assertTrue($guard->claim(2));
    }

    public function testFullRewindsTheMarksBeforeExtractingButNotInADryRun(): void
    {
        foreach ([[false, 1], [true, 0]] as [$dryRun, $resets]) {
            [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();
            $user = new User();
            $userRepo->method('findAllIds')->willReturn([1]);
            $userRepo->method('find')->willReturn($user);
            $convRepo->expects($this->exactly($resets))->method('resetConsolidationMarks')->with($user);

            $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run(dryRun: $dryRun, full: true);
        }
    }

    /** memory_save already put it in the inbox: the extraction is told, and what it finds is tied to the conversation */
    #[AllowMockObjectsWithoutExpectations]
    public function testWhatMemorySaveAlreadyNotedIsPassedToTheExtractionAndWhatItFindsKeepsItsOrigin(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);
        $memRepo->method('findSavedInConversation')->willReturnCallback(static fn (Conversation $c): array => $c === $conversation ? [
            (new Memory())->setContent('Possède une Golf de 2017'),
            (new Memory())->setContent('A une fille'),
        ] : []);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(1, 'user', str_repeat('a', 250))]);
        $llm->expects($this->once())->method('extractMemories')
            ->with($this->anything(), $this->anything(), $this->anything(), ['Possède une Golf de 2017', 'A une fille'])
            ->willReturn(Extraction::of([new LabelledFact('Fact A', 'Famille')]));

        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $o) use (&$persisted): void {
            $persisted[] = $o;
        });

        (new MemoryMaintenanceRunner($userRepo, $convRepo, $msgRepo, $llm, new TranscriptRenderer(), $filer, $em, memoryRepository: $memRepo))->run();

        $memories = array_values(array_filter($persisted, static fn (object $o): bool => $o instanceof Memory));
        $this->assertCount(1, $memories);
        $this->assertSame(MemorySource::EXTRACTED, $memories[0]->getSource());
        $this->assertSame($conversation, $memories[0]->getConversation());
    }

    /** the model reuses a theme's name only if it is told which themes exist — "Other" is not a subject */
    #[AllowMockObjectsWithoutExpectations]
    public function testTheExtractionIsToldWhichThemesTheOwnerAlreadyHas(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user);
        $themeRepo = $this->createStub(MemoryThemeRepository::class);
        $themeRepo->method('findByOwner')->willReturn([
            (new MemoryTheme())->setName('Voiture')->writeSummaries('Les voitures de Chloé', null),
            (new MemoryTheme())->setName('Other')->setCatchAll(true),
        ]);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$conversation]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(3, 'user', str_repeat('a', 500))]);
        $llm->expects($this->once())->method('extractMemories')
            ->with($this->anything(), $this->anything(), [['name' => 'Voiture', 'summary' => 'Les voitures de Chloé']])
            ->willReturn(Extraction::of([]));

        (new MemoryMaintenanceRunner($userRepo, $convRepo, $msgRepo, $llm, new TranscriptRenderer(), $filer, $em, themeRepository: $themeRepo))->run(dryRun: true);
    }

    /** a dry run with --full replays what was already mined, from the first message, and writes nothing */
    #[AllowMockObjectsWithoutExpectations]
    public function testADryRunWithFullReadsFromTheStartAndIgnoresTheMarks(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $conversation = (new Conversation())->setOwner($user)->setConsolidatedUntilId(42);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $msgRepo = $this->createMock(ChatMessageRepository::class);
        $convRepo->expects($this->once())->method('findConsolidationCandidates')
            ->with($user, $this->anything(), $this->anything(), true)
            ->willReturn([$conversation]);
        $msgRepo->expects($this->atLeastOnce())->method('sumContentLengthAfterId')->with($conversation, 0)->willReturn(1_000);
        $msgRepo->expects($this->once())->method('findNonErrorAfterId')->with($conversation, 0)->willReturn([self::makeMessage(3, 'user', str_repeat('a', 500))]);
        $llm->expects($this->once())->method('extractMemories')->willReturn(Extraction::of([new LabelledFact('Fact A', 'Famille')]));
        $convRepo->expects($this->never())->method('persistConsolidationMark');
        $convRepo->expects($this->never())->method('resetConsolidationMarks');
        $em->expects($this->never())->method('flush');

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run(dryRun: true, full: true);

        $this->assertSame(1, $report['memories']);
    }

    /**
     * One conversation's breakdown used to end the batch. With one call per conversation the pass
     * must carry on — MAX_CALLS_PER_USER is what bounds the damage.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testABrokenDownConversationDoesNotStopTheFollowingOnes(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();
        $broken = (new Conversation())->setOwner($user);
        $healthy = (new Conversation())->setOwner($user);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($broken, 7);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($healthy, 8);

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([$broken, $healthy]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(3, 'user', str_repeat('a', 400))]);

        $llm->method('extractMemories')->willReturnOnConsecutiveCalls(null, Extraction::of([new LabelledFact('Fact A', 'Famille')]));

        // only the healthy one is stamped: the broken one keeps its place for the next night
        $convRepo->expects($this->once())->method('persistConsolidationMark')
            ->with(8, 3);

        $report = $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        $this->assertSame(2, $report['calls']);
        $this->assertSame(1, $report['conversations']);
        $this->assertSame(1, $report['memories']);
    }

    /**
     * The regression behind the asymmetric caps: at a shared 300, the assistant's replies ate the
     * conversation's budget and the user's own words — the only source of facts — never made it in.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testAChattyAssistantDoesNotEvictTheUserMessages(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();

        $messages = [self::makeMessage(1, 'user', str_repeat('u', 3_000))];
        foreach (range(2, 6) as $id) {
            $messages[] = self::makeMessage($id, 'assistant', str_repeat('a', 3_000));
        }
        $messages[] = self::makeMessage(7, 'user', str_repeat('z', 3_000));

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([(new Conversation())->setOwner($user)]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(21_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn($messages);

        $transcript = '';
        $llm->method('extractMemories')->willReturnCallback(
            static function (string $document) use (&$transcript): Extraction {
                $transcript = $document;

                return Extraction::of([]);
            },
        );

        $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run();

        // 2,000 + 5×400 + 2,000 = 6,000, under the 12,000 budget: the trailing user message survives
        $this->assertSame(2_000, mb_substr_count($transcript, 'u'));
        $this->assertSame(2_000, mb_substr_count($transcript, 'z'));
    }

    /** what --dry-run prints; a breakdown has to show up too, or it reads as "found nothing" */
    #[AllowMockObjectsWithoutExpectations]
    public function testTheExtractionCallbackFiresPerConversationIncludingOnABreakdown(): void
    {
        [$userRepo, $memRepo, $convRepo, $msgRepo, $llm, $filer, $em] = $this->makeMocks();

        $user = new User();

        $userRepo->method('findAllIds')->willReturn([1]);
        $userRepo->method('find')->willReturn($user);
        $convRepo->method('findConsolidationCandidates')->willReturn([
            (new Conversation())->setOwner($user)->setTitle('Bike helmet'),
            (new Conversation())->setOwner($user)->setTitle('Broken'),
        ]);
        $memRepo->method('findByOwner')->willReturn([]);
        $msgRepo->method('sumContentLengthAfterId')->willReturn(1_000);
        $msgRepo->method('findNonErrorAfterId')->willReturn([self::makeMessage(1, 'user', str_repeat('a', 400))]);

        $llm->method('extractMemories')->willReturnOnConsecutiveCalls(Extraction::of([new LabelledFact('Cycles with his daughter', 'Famille')]), null);

        $seen = [];
        $this->makeRunner($userRepo, $convRepo, $msgRepo, $llm, $filer, $em)->run(
            null,
            true,
            static function (Conversation $conversation, ?Extraction $extraction) use (&$seen): void {
                $seen[] = [$conversation->getTitle(), $extraction?->facts];
            },
        );

        $this->assertEquals([
            ['Bike helmet', [new LabelledFact('Cycles with his daughter', 'Famille')]],
            ['Broken', null],
        ], $seen);
    }
}
