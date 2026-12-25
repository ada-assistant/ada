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

namespace App\Ai\Round;

use App\Ai\Context\TokenEstimator;
use App\Ai\ConversationContext;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Tier\ActiveTierResolver;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The structural guard against "maximum context length" 400s: whatever survives (or slips past)
 * the per-tool caps and the ExplainingToolbox net, this is the last line of defense that looks
 * at the bag as a whole and reacts to its actual size.
 *
 * Priority -70: after ToolGatingRoundProcessor (-60), so $options['tools'] already reflects the
 * tools actually offered to the model; after the system-section input processors, whose combined
 * output is baked into the MessageBag before Execution\Runner ever calls
 * PlatformInterface::invoke(), so the estimate covers the real assembled prompt. Re-applied every
 * round on purpose (see RoundAwarePlatform's docblock): ai-agent 0.13's Runner calls invoke() once
 * per tool round-trip with the same growing MessageBag, so this processor sees the bag get
 * bigger, one round at a time.
 *
 * Invariants, load-bearing:
 *  - never delete a ToolCallMessage, only shrink its content. An OpenAI-compatible endpoint
 *    rejects a "tool" message without its matching assistant "tool_calls" entry (and vice
 *    versa) — deleting one guarantees the exact 400 this processor exists to prevent.
 *  - never touch UserMessage / SystemMessage, nor what an AssistantMessage says or calls. The
 *    conversation-level rolling window is App\Ai\History\ConversationHistoryBuilder's job; this
 *    processor only reacts to the intra-turn growth caused by tool calls. The one exception is the
 *    reasoning trace of an earlier round: the normalizer replays it as `reasoning_content`, a
 *    reasoning model piles up thousands of tokens of it per round, and nothing later needs it. It
 *    goes first, before any tool result — those are the data the turn is reading.
 *  - never edit a turn that carries signed reasoning (a native Anthropic, Gemini or OpenAI tier): the
 *    signature binds the reasoning to the history it was produced on, and the provider answers an
 *    edited one with a 400. Such a model has a window far above this budget.
 *  - mutate the bag in place via MessageBag::replace(), never rebuild it with `new MessageBag(...)`.
 *    Execution\Runner holds its own reference to this exact bag instance and keeps appending to it
 *    across rounds — a rebuilt bag would silently discard the elision the moment the next round's
 *    invoke() call reads the Runner's (untouched) original instead.
 *
 * Eliding the *oldest* results rewrites the middle of the prompt, which is exactly the kind of
 * mutation the rest of the pipeline is built to avoid (the prompt prefix stays byte-identical from turn to turn):
 * a self-hosted backend re-prefills everything after the first elided result. Accepted here, and
 * only here, because this processor does not run until the budget is already blown — and the
 * alternative at that point is a hard 400 from the provider, not a cache hit. It then trims down to
 * TRIM_TARGET of the budget, so the rewrite happens once and the next rounds are cached again.
 */
#[AsRoundProcessor(priority: -70)]
final readonly class ContextBudgetRoundProcessor implements RoundProcessorInterface
{
    private const int STUB_PREVIEW_CHARS = 200;

    private const float TRIM_TARGET = 0.8;

    private const string ELIDED_KEY = 'ada_context_elided';

    public function __construct(
        private TokenEstimator $estimator,
        private ConversationContext $conversationContext,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_CONTEXT_BUDGET_TOKENS)%')]
        private int $budgetTokens,
        #[Autowire('%env(int:ada:ADA_CONTEXT_KEEP_TOOL_RESULTS)%')]
        private int $keepRecentToolResults,
        #[Autowire('%env(int:ada:ADA_MAX_OUTPUT_TOKENS)%')]
        private int $maxOutputTokens,
        private ?ActiveTierResolver $activeTier = null,
    ) {
    }

    public function process(Round $round): void
    {
        // the model's own budget (a sub-task's, inside a delegation) wins over the global one;
        // 0 is the escape hatch — no extra boolean flag to keep in sync
        $tier = $this->activeTier?->resolve();
        $budget = $tier->contextBudgetTokens ?? $this->budgetTokens;
        if ($budget <= 0) {
            return;
        }

        $bag = $round->getMessageBag();

        // what this very request may generate: a delegated sub-task asks for fewer tokens than the
        // main turn, and reserving the global ceiling for it would starve what it can read
        $options = $round->getOptions();
        $reservedOutput = \is_int($options['max_tokens'] ?? null) ? $options['max_tokens'] : $this->maxOutputTokens;

        $overhead = $this->estimator->estimateTools($options['tools'] ?? []) + $reservedOutput;
        $total = $this->estimator->estimateBag($bag) + $overhead;

        // nominal path, taken on almost every pass: no allocation, no log
        if ($total <= $budget) {
            return;
        }

        // signed reasoning stands for the exact history it was produced on: a provider that signs it
        // (Anthropic, Gemini, OpenAI's Responses) refuses a request whose earlier rounds were edited
        // or lost theirs, so this turn is left to the model's own window
        if ($this->holdsSignedReasoning($bag->getMessages())) {
            $conversation = $this->conversationContext->get();
            $this->logger->warning('Context budget exceeded; the turn carries signed reasoning and is sent whole.', [
                'conversation_id' => $conversation?->getId(),
                'owner_id' => $conversation?->getOwner()?->getId(),
                'budget' => $budget,
                'estimated_tokens' => $total,
            ]);

            return;
        }

        // one rewrite, then rounds that leave the history alone: trimmed to the budget itself, every
        // later round would stub one more result and move the point the provider's cache stops at
        $target = (int) ($budget * self::TRIM_TARGET);

        $reasoningDropped = 0;
        foreach ($this->messagesWithOlderReasoning($bag->getMessages()) as $message) {
            $bare = new AssistantMessage(...array_values(array_filter(
                $message->getContent(),
                static fn (ContentInterface $part): bool => !$part instanceof Thinking,
            )));

            $total += $this->estimator->estimateMessage($bare) - $this->estimator->estimateMessage($message);
            $bag->replace($message->getId(), $bare);
            ++$reasoningDropped;

            if ($total <= $target) {
                $this->report($total, 0, true, $reasoningDropped, $budget);

                return;
            }
        }

        $candidates = $this->elidableMessages($bag->getMessages());
        if ([] === $candidates) {
            $this->report($total, 0, false, $reasoningDropped, $budget);

            return;
        }

        $elided = 0;
        foreach ($candidates as $message) {
            $stub = $this->stub($message);

            $total -= $this->estimator->estimateMessage($message);
            $bag->replace($message->getId(), $stub);
            $total += $this->estimator->estimateMessage($stub);
            ++$elided;

            if ($total <= $target) {
                break;
            }
        }

        $this->report($total, $elided, $total <= $budget, $reasoningDropped, $budget);
    }

    /**
     * @param list<MessageInterface> $messages
     */
    private function holdsSignedReasoning(array $messages): bool
    {
        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->getContent() : [] as $part) {
                if ($part instanceof Thinking && null !== $part->getSignature()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<MessageInterface> $messages
     *
     * @return list<AssistantMessage> oldest first; the latest assistant message keeps its reasoning,
     *                                and one that would be left with no content at all is not a candidate
     */
    private function messagesWithOlderReasoning(array $messages): array
    {
        $assistants = array_values(array_filter($messages, static fn (MessageInterface $message): bool => $message instanceof AssistantMessage));
        array_pop($assistants);

        return array_values(array_filter(
            $assistants,
            static fn (AssistantMessage $message): bool => $message->hasThinking()
                && [] !== array_filter($message->getContent(), static fn (ContentInterface $part): bool => !$part instanceof Thinking),
        ));
    }

    /**
     * @param list<MessageInterface> $messages
     *
     * @return list<ToolCallMessage> oldest first
     */
    private function elidableMessages(array $messages): array
    {
        $candidates = [];
        foreach ($messages as $message) {
            if ($message instanceof ToolCallMessage && !$message->getMetadata()->has(self::ELIDED_KEY)) {
                $candidates[] = $message;
            }
        }

        // the model needs the results of the round it is currently reasoning about
        return \array_slice($candidates, 0, max(0, \count($candidates) - max(0, $this->keepRecentToolResults)));
    }

    private function stub(ToolCallMessage $message): ToolCallMessage
    {
        $text = $message->asText() ?? '';
        $preview = mb_substr($text, 0, self::STUB_PREVIEW_CHARS);

        $stub = Message::ofToolCall($message->getToolCall(), \sprintf(
            '[Earlier result of "%s" dropped to stay within the context budget (%d characters). It started with: %s… If you already used this data, keep going. Note what you need from a result as soon as you have read it: do not re-run a tool to read everything again. If one specific item is still missing, re-run it with narrower arguments (a single source, a shorter period) — never the identical call.]',
            $message->getToolCall()->getName(),
            mb_strlen($text),
            $preview,
        ));
        $stub->getMetadata()->add(self::ELIDED_KEY, true);

        return $stub;
    }

    private function report(int $totalAfter, int $elidedCount, bool $withinBudget, int $reasoningDropped, int $budget): void
    {
        $conversation = $this->conversationContext->get();
        $context = [
            'conversation_id' => $conversation?->getId(),
            'owner_id' => $conversation?->getOwner()?->getId(),
            'budget' => $budget,
            'estimated_tokens' => $totalAfter,
            'elided_count' => $elidedCount,
            'reasoning_dropped' => $reasoningDropped,
        ];

        if ($withinBudget) {
            $this->logger->warning(0 === $elidedCount ? 'Context budget exceeded; older reasoning was dropped.' : 'Context budget exceeded; oldest tool results were elided.', $context);

            return;
        }

        // logged at error, not warning: fingers_crossed discards warnings in prod, and this is
        // the exact signal that a "maximum context length" 400 is about to happen
        $this->logger->error('Context budget still exceeded after eliding every elidable tool result.', $context);
    }
}
