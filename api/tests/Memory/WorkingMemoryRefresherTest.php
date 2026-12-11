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

use App\Ai\Context\TokenEstimator;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Entity\User;
use App\Memory\MemoryLlm;
use App\Memory\WorkingMemoryRefresher;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the rolling-window compaction logic in WorkingMemoryRefresher.
 *
 * Key invariants under test:
 *  - compactIfNeeded() never calls the LLM when unsummarized < bufferThreshold.
 *  - compactIfNeeded() folds the oldest messages, keeps keepRecent, advances watermark.
 *  - The fold boundary is extended to avoid an orphaned assistant row at the window start.
 *  - compactIfNeeded() returns false and skips the LLM when there is no owner.
 *  - State is written onto the Conversation entity (no EntityManager::persist()).
 */
final class WorkingMemoryRefresherTest extends TestCase
{
    private const int KEEP_RECENT = 5;
    private const int BUFFER_THRESHOLD = 10;

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    /** Build a ChatMessage with a numeric id set via reflection. */
    private static function makeMessage(int $id, string $role = 'user', string $content = 'hello'): ChatMessage
    {
        $msg = (new ChatMessage())->setRole($role)->setContent($content);
        (new \ReflectionProperty(ChatMessage::class, 'id'))->setValue($msg, $id);

        return $msg;
    }

    /**
     * Build a sequence of (user, assistant, user, assistant, …) messages
     * with sequential ids starting at $startId.
     *
     * @return list<ChatMessage>
     */
    private static function makeMessages(int $count, int $startId = 1): array
    {
        $messages = [];
        for ($i = 0; $i < $count; ++$i) {
            $role = 0 === $i % 2 ? 'user' : 'assistant';
            $messages[] = self::makeMessage($startId + $i, $role);
        }

        return $messages;
    }

    /**
     * @param list<ChatMessage> $allMessages
     *
     * @return array{WorkingMemoryRefresher, Stub&ChatMessageRepository, MockObject&MemoryLlm}
     */
    private function makeRefresher(
        int $unsummarizedCount,
        array $allMessages,
        string $foldedSummary = 'Folded summary.',
        int $bufferTokens = 0,
        int $unsummarizedChars = 0,
        ?LoggerInterface $logger = null,
        ?ConversationRepository $conversationRepository = null,
        bool $consuming = false,
    ): array {
        $chatMessageRepo = $this->createStub(ChatMessageRepository::class);
        if ($consuming) {
            // what a real repository does: only the rows after the watermark are left
            $after = static fn (int $watermark): array => array_values(array_filter($allMessages, static fn (ChatMessage $m): bool => $m->getId() > $watermark));
            $chatMessageRepo->method('countNonErrorAfterId')->willReturnCallback(static fn (Conversation $c, int $watermark): int => \count($after($watermark)));
            $chatMessageRepo->method('findNonErrorAfterId')->willReturnCallback(static fn (Conversation $c, int $watermark): array => $after($watermark));
        } else {
            $chatMessageRepo->method('countNonErrorAfterId')->willReturn($unsummarizedCount);
            $chatMessageRepo->method('findNonErrorAfterId')->willReturn($allMessages);
        }
        $chatMessageRepo->method('sumContentLengthAfterId')->willReturn($unsummarizedChars);

        $memoryLlm = $this->createMock(MemoryLlm::class);
        $memoryLlm->method('foldWorkingSummary')->willReturn($foldedSummary);

        if (null === $conversationRepository) {
            $conversationRepository = $this->createStub(ConversationRepository::class);
            $conversationRepository->method('persistFold')->willReturn(true);
        }

        $refresher = new WorkingMemoryRefresher(
            $chatMessageRepo,
            $conversationRepository,
            $memoryLlm,
            new TokenEstimator(),
            self::KEEP_RECENT,
            self::BUFFER_THRESHOLD,
            $bufferTokens,
            $logger,
        );

        return [$refresher, $chatMessageRepo, $memoryLlm];
    }

    private static function conversationWithOwner(?int $watermark = null, ?string $summary = null): Conversation
    {
        $c = (new Conversation())->setOwner(new User());
        if (null !== $watermark) {
            $c->setSummarizedUntilId($watermark);
        }
        if (null !== $summary) {
            $c->setSummary($summary);
        }

        return $c;
    }

    // ──────────────────────────────────────────────────────────────
    //  compactIfNeeded — guard cases
    // ──────────────────────────────────────────────────────────────

    public function testCompactIfNeededNoOwnerReturnsEarly(): void
    {
        [$refresher, , $llm] = $this->makeRefresher(12, self::makeMessages(12));

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compactIfNeeded(new Conversation()));
    }

    public function testCompactIfNeededBelowThresholdNoLlmCall(): void
    {
        // 9 unsummarized < threshold(10): nothing should happen.
        [$refresher, , $llm] = $this->makeRefresher(9, self::makeMessages(9));

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compactIfNeeded(self::conversationWithOwner()));
    }

    public function testCompactIfNeededExactlyAtThresholdFolds(): void
    {
        // 10 unsummarized >= threshold(10): must fold.
        [$refresher, , $llm] = $this->makeRefresher(10, self::makeMessages(10));

        $llm->expects($this->once())->method('foldWorkingSummary');

        $this->assertGreaterThan(0, $refresher->compactIfNeeded(self::conversationWithOwner()));
    }

    public function testCompactIfNeededWaitsForTheTokenBudgetWhenOneIsSet(): void
    {
        // past the message count, but the window is still small: a fold here would rewrite the
        // system message — and invalidate the backend's cached prefix — for almost nothing
        [$refresher, , $llm] = $this->makeRefresher(12, self::makeMessages(12), bufferTokens: 1_000, unsummarizedChars: 600);

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compactIfNeeded(self::conversationWithOwner()));
    }

    public function testCompactIfNeededFoldsOnceTheTokenBudgetIsReached(): void
    {
        [$refresher, , $llm] = $this->makeRefresher(12, self::makeMessages(12), bufferTokens: 1_000, unsummarizedChars: 9_000);

        $llm->expects($this->once())->method('foldWorkingSummary');

        $this->assertGreaterThan(0, $refresher->compactIfNeeded(self::conversationWithOwner()));
    }

    public function testCompactIfNeededKeepsTheCountAsAFloorBelowTheTokenBudget(): void
    {
        // a huge window that has not reached the message floor yet stays untouched: the floor is
        // what keeps a fold worth its LLM call
        [$refresher, , $llm] = $this->makeRefresher(9, self::makeMessages(9), bufferTokens: 1_000, unsummarizedChars: 90_000);

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compactIfNeeded(self::conversationWithOwner()));
    }

    // ──────────────────────────────────────────────────────────────
    //  compactIfNeeded — fold mechanics
    // ──────────────────────────────────────────────────────────────

    public function testCompactIfNeededFoldsOldestKeepsRecent(): void
    {
        // 11 messages, ids 1–11. keepRecent=5 ⇒ nominal foldCount=6.
        // all[6] = id=7, role=user (index 6 is even) ⇒ no boundary extension.
        // Fold covers ids 1–6; window = ids 7–11 (5 raw messages).
        $messages = self::makeMessages(11, startId: 1);
        [$refresher, , $llm] = $this->makeRefresher(11, $messages);

        $llm->expects($this->once())
            ->method('foldWorkingSummary')
            ->with(
                null, // no prior summary
                $this->callback(static fn (array $folded): bool => 6 === \count($folded) && 1 === $folded[0]->getId() && 6 === $folded[5]->getId()),
            );

        $refresher->compactIfNeeded(self::conversationWithOwner());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompactIfNeededWatermarkAdvancesToLastFoldedId(): void
    {
        // 11 messages, ids 1–11. Nominal foldCount=6, no extension (all[6] is user).
        // Watermark must advance to id=6 (last folded message) on the conversation.
        $messages = self::makeMessages(11, startId: 1);
        [$refresher] = $this->makeRefresher(11, $messages);

        $conversation = self::conversationWithOwner();
        $refresher->compactIfNeeded($conversation);

        $this->assertSame(6, $conversation->getSummarizedUntilId());
    }

    public function testCompactIfNeededExtendsBoundaryIfFirstRemainingIsAssistant(): void
    {
        // 10 messages (alternating user/assistant): ids 1–10.
        // keepRecent=5 ⇒ nominal foldCount=5.
        // After folding ids 1–5, the first remaining is id 6 (role = assistant).
        // The fold should be extended to include id 6 so the window starts on id 7 (user).
        $messages = self::makeMessages(10, startId: 1);
        $this->assertSame('user', $messages[0]->getRole()); // id=1
        $this->assertSame('assistant', $messages[5]->getRole()); // id=6

        [$refresher, , $llm] = $this->makeRefresher(10, $messages);

        // Fold must include 6 messages (ids 1–6, extending to turn boundary).
        $llm->expects($this->once())
            ->method('foldWorkingSummary')
            ->with(
                null,
                $this->callback(static fn (array $folded): bool => 6 === \count($folded) && 6 === $folded[5]->getId()),
            );

        $refresher->compactIfNeeded(self::conversationWithOwner());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompactIfNeededWritesSummaryToConversation(): void
    {
        $messages = self::makeMessages(10, startId: 1);
        [$refresher] = $this->makeRefresher(10, $messages);

        $conversation = self::conversationWithOwner();
        $refresher->compactIfNeeded($conversation);

        $this->assertSame('Folded summary.', $conversation->getSummary());
    }

    public function testCompactIfNeededPassesPriorSummaryToLlm(): void
    {
        $messages = self::makeMessages(10, startId: 1);
        [$refresher, , $llm] = $this->makeRefresher(10, $messages);

        $llm->expects($this->once())
            ->method('foldWorkingSummary')
            ->with('Prior summary.', $this->anything());

        $refresher->compactIfNeeded(self::conversationWithOwner(summary: 'Prior summary.'));
    }

    // ──────────────────────────────────────────────────────────────
    //  Empty-response guard (LLM failure / null content)
    // ──────────────────────────────────────────────────────────────

    #[AllowMockObjectsWithoutExpectations]
    public function testEmptyLlmResponsePreservesExistingSummaryAndWatermark(): void
    {
        // A whitespace-only (i.e. empty) fold must not wipe the summary nor advance
        // the watermark: the rows stay unsummarized to be retried on the next fold.
        [$refresher] = $this->makeRefresher(10, self::makeMessages(10), foldedSummary: "  \n ");

        $conversation = self::conversationWithOwner(watermark: 3, summary: 'Prior summary.');
        $result = $refresher->compactIfNeeded($conversation);

        $this->assertSame(0, $result);
        $this->assertSame('Prior summary.', $conversation->getSummary());
        $this->assertSame(3, $conversation->getSummarizedUntilId());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAnEmptyFoldIsLoggedAndASuccessfulOneToo(): void
    {
        $logger = new RecordingLogger();

        [$failing] = $this->makeRefresher(10, self::makeMessages(10), foldedSummary: '', logger: $logger);
        $failing->compactIfNeeded(self::conversationWithOwner(watermark: 3));
        [$working] = $this->makeRefresher(10, self::makeMessages(10), logger: $logger);
        $working->compactIfNeeded(self::conversationWithOwner(watermark: 3));

        $this->assertSame(['warning', 'info'], array_column($logger->records, 'level'));
    }

    // ──────────────────────────────────────────────────────────────
    //  Conditional write (a concurrent fold must not be overwritten)
    // ──────────────────────────────────────────────────────────────

    #[AllowMockObjectsWithoutExpectations]
    public function testTheFoldIsWrittenConditionallyOnTheWatermarkItStartedFrom(): void
    {
        $repository = $this->createMock(ConversationRepository::class);
        $repository->expects($this->once())
            ->method('persistFold')
            ->with(42, 3, 9, 'Folded summary.')
            ->willReturn(true);
        [$refresher] = $this->makeRefresher(10, self::makeMessages(10, startId: 4), conversationRepository: $repository);

        $conversation = self::conversationWithOwner(watermark: 3);
        (new \ReflectionProperty(Conversation::class, 'id'))->setValue($conversation, 42);

        $this->assertGreaterThan(0, $refresher->compactIfNeeded($conversation));
        $this->assertSame(9, $conversation->getSummarizedUntilId());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testAFoldThatLostTheRaceLeavesTheConversationUntouched(): void
    {
        $repository = $this->createStub(ConversationRepository::class);
        $repository->method('persistFold')->willReturn(false);
        $logger = new RecordingLogger();
        [$refresher] = $this->makeRefresher(10, self::makeMessages(10, startId: 4), logger: $logger, conversationRepository: $repository);

        $conversation = self::conversationWithOwner(watermark: 3, summary: 'Prior summary.');
        $conversation->setContextTokens(5000);

        $this->assertSame(0, $refresher->compactIfNeeded($conversation));
        $this->assertSame('Prior summary.', $conversation->getSummary());
        $this->assertSame(3, $conversation->getSummarizedUntilId());
        $this->assertSame(5000, $conversation->getContextTokens());
        $this->assertSame(['info'], array_column($logger->records, 'level'));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testASuccessfulFoldEmptiesTheContextGauge(): void
    {
        [$refresher] = $this->makeRefresher(10, self::makeMessages(10));

        $conversation = self::conversationWithOwner();
        $conversation->setContextTokens(5000);
        $refresher->compactIfNeeded($conversation);

        $this->assertNull($conversation->getContextTokens());
    }

    // ──────────────────────────────────────────────────────────────
    //  compact — forced fold (/compact)
    // ──────────────────────────────────────────────────────────────

    public function testCompactFoldsBelowTheThresholdButKeepsTheRecentRows(): void
    {
        // 7 unsummarized is under the threshold (10): the automatic path would wait, this one does not
        [$refresher, , $llm] = $this->makeRefresher(7, self::makeMessages(7), consuming: true);

        $llm->expects($this->once())
            ->method('foldWorkingSummary')
            ->with(null, $this->callback(static fn (array $folded): bool => 2 === \count($folded)));

        $conversation = self::conversationWithOwner();

        $this->assertSame(2, $refresher->compact($conversation));
        $this->assertSame(2, $conversation->getSummarizedUntilId());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompactDoesNothingWhenOnlyTheRecentRowsRemain(): void
    {
        [$refresher, , $llm] = $this->makeRefresher(self::KEEP_RECENT, self::makeMessages(self::KEEP_RECENT));

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compact(self::conversationWithOwner()));
    }

    public function testCompactWorksThroughALongBacklogInBoundedPasses(): void
    {
        // each LLM call reads at most ~5 000 characters: 10 rows a pass, 3 passes at most
        [$refresher, , $llm] = $this->makeRefresher(60, self::makeMessages(60), consuming: true);

        $llm->expects($this->exactly(3))->method('foldWorkingSummary');

        $this->assertSame(30, $refresher->compact(self::conversationWithOwner()));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompactDoesNothingWithoutAnOwner(): void
    {
        [$refresher, , $llm] = $this->makeRefresher(30, self::makeMessages(30));

        $llm->expects($this->never())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compact(new Conversation()));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testCompactStopsAtTheFirstPassThatFoldsNothing(): void
    {
        $repository = $this->createStub(ConversationRepository::class);
        $repository->method('persistFold')->willReturn(false);
        [$refresher, , $llm] = $this->makeRefresher(60, self::makeMessages(60), conversationRepository: $repository);

        $llm->expects($this->once())->method('foldWorkingSummary');

        $this->assertSame(0, $refresher->compact(self::conversationWithOwner()));
    }
}
