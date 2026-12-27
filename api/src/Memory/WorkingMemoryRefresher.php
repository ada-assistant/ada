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

namespace App\Memory;

use App\Ai\Context\TokenEstimator;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\NoTierConfiguredException;
use App\Entity\ChatMessage;
use App\Entity\Conversation;
use App\Repository\ChatMessageRepository;
use App\Repository\ConversationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class WorkingMemoryRefresher
{
    private const int COMPACT_ROWS_PER_PASS = 10;
    private const int COMPACT_MAX_PASSES = 3;

    // the share of the model's context budget the raw dialogue may take before it is folded, and
    // the share a fold brings it back to: far enough apart that one fold buys many turns
    private const float FOLD_AT = 0.6;
    private const float FOLD_TO = 0.3;
    // one fold call reads fold_chars: a backlog larger than this many calls is finished after the next turns
    private const int BUDGET_MAX_PASSES = 8;

    public function __construct(
        private ChatMessageRepository $chatMessageRepository,
        private ConversationRepository $conversationRepository,
        private MemoryLlm $memoryLlm,
        private TokenEstimator $tokenEstimator,
        #[Autowire('%env(int:ada:ADA_MEMORY_KEEP_RECENT)%')]
        private int $keepRecent,
        #[Autowire('%env(int:ada:ADA_MEMORY_BUFFER_THRESHOLD)%')]
        private int $bufferThreshold,
        // 0 sizes the fold on the context budget of the conversation's model; without a budget
        // either, the message count is the sole trigger
        #[Autowire('%env(int:ada:ADA_MEMORY_BUFFER_TOKENS)%')]
        private int $bufferTokens = 0,
        private ?LoggerInterface $logger = null,
        private ?ConfiguredTiers $tiers = null,
        #[Autowire('%env(int:ada:ADA_CONTEXT_BUDGET_TOKENS)%')]
        private int $contextBudgetTokens = 0,
        // what one call to the memory model reads of the messages it folds
        #[Autowire('%env(int:ada:ADA_MEMORY_FOLD_CHARS)%')]
        private int $foldChars = MemoryLlm::FOLD_CHARS,
    ) {
    }

    /**
     * A fold rewrites the summary — which lives in the system message — and moves the watermark,
     * so it is the one event that legitimately invalidates a conversation's whole cached prompt
     * prefix. It should therefore be rare and large, not small and frequent: with the message
     * count as the only trigger it fires roughly every five turns, whatever the messages weigh.
     * So the fold follows the model: while the raw dialogue fits a share of its context budget
     * (the number the context gauge counts against) nothing is folded, and a model with a large
     * budget keeps a long conversation whole. `advanced.memory.buffer_tokens` replaces that share
     * with a fixed size; the count is then the floor below which a fold is not worth an LLM call.
     *
     * @return int the number of rows folded, 0 when nothing was done
     */
    public function compactIfNeeded(Conversation $conversation): int
    {
        if (null === $conversation->getOwner()) {
            return 0;
        }

        $watermark = $conversation->getSummarizedUntilId() ?? 0;

        $budget = 0 === $this->bufferTokens ? $this->contextBudget($conversation) : 0;
        if ($budget > 0) {
            return $this->compactToBudget($conversation, $watermark, $budget);
        }

        $unsummarized = $this->chatMessageRepository->countNonErrorAfterId($conversation, $watermark);

        // >= threshold (not ==) to absorb the +2-rows-per-turn cadence
        if ($unsummarized < $this->bufferThreshold) {
            return 0;
        }

        if ($this->bufferTokens > 0 && $this->estimatedTokens($conversation, $watermark) < $this->bufferTokens) {
            return 0;
        }

        return $this->fold($conversation, $watermark, max(0, $unsummarized - $this->keepRecent));
    }

    /**
     * Whether the conversation would be folded now: what a caller about to send it checks, since a
     * conversation moved to a model with a smaller budget no longer fits before its next turn.
     */
    public function exceedsBudget(Conversation $conversation): bool
    {
        $budget = 0 === $this->bufferTokens ? $this->contextBudget($conversation) : 0;

        return $budget > 0 && $this->estimatedTokens($conversation, $conversation->getSummarizedUntilId() ?? 0) >= (int) (self::FOLD_AT * $budget);
    }

    private function compactToBudget(Conversation $conversation, int $watermark, int $budget): int
    {
        $tokens = $this->estimatedTokens($conversation, $watermark);
        if ($tokens < (int) (self::FOLD_AT * $budget)) {
            return 0;
        }

        /** @var list<ChatMessage> $rows */
        $rows = $this->chatMessageRepository->findNonErrorAfterId($conversation, $watermark);
        // the latest row is the turn being asked or just answered: it is never folded
        $foldable = \count($rows) - max(1, $this->keepRecent);
        $excess = $tokens - (int) (self::FOLD_TO * $budget);

        $count = 0;
        for ($removed = 0; $count < $foldable && $removed < $excess; ++$count) {
            $removed += $this->tokenEstimator->fromChars(mb_strlen((string) $rows[$count]->getContent()));
        }

        $folded = 0;
        for ($pass = 0; $pass < self::BUDGET_MAX_PASSES && $folded < $count; ++$pass) {
            $done = $this->fold($conversation, $conversation->getSummarizedUntilId() ?? 0, $count - $folded);
            if (0 === $done) {
                break;
            }

            $folded += $done;
        }

        return $folded;
    }

    private function contextBudget(Conversation $conversation): int
    {
        try {
            return $this->tiers?->resolveFor($conversation)->contextBudgetTokens ?? $this->contextBudgetTokens;
        } catch (NoTierConfiguredException) {
            return $this->contextBudgetTokens;
        }
    }

    /**
     * Folds on request, whatever the thresholds say, keeping the `keep_recent` latest rows raw.
     * MemoryLlm reads at most ~5 000 characters of transcript per call, so a long backlog goes
     * in a few passes of a bounded size rather than one call that would drop its beginning.
     *
     * @return int the number of rows folded, 0 when there was nothing to fold
     */
    public function compact(Conversation $conversation): int
    {
        $folded = 0;

        for ($pass = 0; $pass < self::COMPACT_MAX_PASSES; ++$pass) {
            $watermark = $conversation->getSummarizedUntilId() ?? 0;
            $unsummarized = $this->chatMessageRepository->countNonErrorAfterId($conversation, $watermark);
            $count = $this->fold($conversation, $watermark, clamp($unsummarized - $this->keepRecent, 0, self::COMPACT_ROWS_PER_PASS));

            if (0 === $count) {
                break;
            }

            $folded += $count;
        }

        return $folded;
    }

    /**
     * How many of the oldest rows fit what the memory model reads in one call: folding more would
     * move the watermark past messages it never saw.
     *
     * @param list<ChatMessage> $rows
     */
    private function rowsOneCallReads(array $rows): int
    {
        $count = 0;
        $chars = 0;
        foreach ($rows as $row) {
            $chars += min(mb_strlen((string) $row->getContent()), $this->charsPerMessage());
            if ($count > 0 && $chars > $this->foldChars) {
                break;
            }
            ++$count;
        }

        return $count;
    }

    private function charsPerMessage(): int
    {
        return max(MemoryLlm::FOLD_CHARS_PER_MESSAGE, intdiv($this->foldChars, 4));
    }

    private function estimatedTokens(Conversation $conversation, int $watermark): int
    {
        return $this->tokenEstimator->fromChars(
            $this->chatMessageRepository->sumContentLengthAfterId($conversation, $watermark),
        );
    }

    /**
     * @param int $foldCount number of rows to fold (starting from the watermark)
     *
     * @return int the number of rows folded, 0 when nothing was written
     */
    private function fold(Conversation $conversation, int $watermark, int $foldCount): int
    {
        if (0 === $foldCount) {
            return 0;
        }

        if (null === $conversation->getOwner()) {
            return 0;
        }

        /** @var list<ChatMessage> $all */
        $all = $this->chatMessageRepository->findNonErrorAfterId($conversation, $watermark);

        if ([] === $all) {
            return 0;
        }

        $foldCount = min($foldCount, \count($all), $this->rowsOneCallReads($all));

        // extend the fold so the raw window starts on a user turn, keeping at least one row raw
        while ($foldCount < \count($all) - 1 && 'assistant' === $all[$foldCount]->getRole()) {
            ++$foldCount;
        }

        $toFold = \array_slice($all, 0, $foldCount);

        $newSummary = $this->memoryLlm->foldWorkingSummary($conversation->getSummary(), $toFold, $conversation->getOwner()->getLocale(), $this->foldChars, $this->charsPerMessage());

        // empty LLM response: don't wipe the summary or advance the watermark, or these rows are silently dropped
        if ('' === trim($newSummary)) {
            $this->logger?->warning('Working-memory compaction produced an empty summary; the conversation was left untouched.', ['conversation_id' => $conversation->getId(), 'rows' => \count($toFold)]);

            return 0;
        }

        $newWatermark = (int) $toFold[\count($toFold) - 1]->getId();

        // the LLM call took seconds: a fold that started from the same watermark (the worker's own
        // after a turn, a manual one) may have landed meanwhile, and writing over it would move the
        // watermark back
        if (!$this->conversationRepository->persistFold((int) $conversation->getId(), $conversation->getSummarizedUntilId(), $newWatermark, $newSummary)) {
            $this->logger?->info('Working-memory compaction lost the race to a concurrent fold; skipping.', ['conversation_id' => $conversation->getId()]);

            return 0;
        }

        // the row is written; mirror it so this request sees it. A fold also empties the gauge: the
        // context just shrank and its new size is unknown until the next request
        $conversation->setSummary($newSummary);
        $conversation->setSummarizedUntilId($newWatermark);
        $conversation->setContextTokens(null);

        // the one event that moves the prompt prefix, so it is worth a line next to the prefix fingerprint warning
        $this->logger?->info('Working memory was compacted.', ['conversation_id' => $conversation->getId(), 'rows_folded' => \count($toFold), 'watermark' => $newWatermark]);

        return \count($toFold);
    }
}
