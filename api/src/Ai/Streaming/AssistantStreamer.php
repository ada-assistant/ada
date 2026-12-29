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

namespace App\Ai\Streaming;

use App\Ai\AgentFactory;
use App\Ai\Citation\CitationRegistry;
use App\Ai\Citation\CitedSources;
use App\Ai\ConversationErrorRecorder;
use App\Ai\Debug\PromptFingerprintCollector;
use App\Ai\Debug\PromptFingerprintStore;
use App\Ai\History\ToolRounds;
use App\Ai\PromptCacheKey;
use App\Ai\Reasoning\ThinkTagFilter;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Entity\Conversation;
use App\Mercure\ConversationEventPublisher;
use App\Messenger\ChatTurnLock;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Exception\MaxIterationsExceededException;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result as UpdateResult;
use Symfony\AI\Agent\Toolbox\Source\SourceCollection;
use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\TokenUsage\TokenUsageAggregation;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * @phpstan-import-type Step from TurnStepCollector
 */
final readonly class AssistantStreamer
{
    // a transport error (e.g. Scaleway's "Idle timeout reached") or a malformed SSE chunk (JsonException)
    // is replayed once, but only when nothing has been streamed to the user yet — see the catch below
    private const int MAX_STREAM_ATTEMPTS = 2;
    private const int STREAM_RETRY_BACKOFF_US = 750_000;

    // observed on Scaleway's gemma-4-26b-a4b-it: the real answer sometimes leaks into the
    // reasoning stream right after one of these (case-insensitive) end-of-thought markers.
    // Longest first: 'end_thought' would otherwise match inside '<end_thought>' and leave a
    // stray '>' at the head of the recovered answer.
    private const array REASONING_LEAK_MARKERS = ['<|end_of_thinking|>', '<|end_thinking|>', '<end_thought>', '</thinking>', '</think>', 'end_thought'];

    public function __construct(
        private AgentFactory $agentFactory,
        private ConversationEventPublisher $streamPublisher,
        private ConfiguredTiers $configuredTiers,
        private ConversationErrorRecorder $errorRecorder,
        private ChatCancellation $cancellation,
        private PromptFingerprintCollector $fingerprints,
        private PromptFingerprintStore $fingerprintStore,
        private TurnStepCollector $steps,
        private RunningTurnStore $runningTurns,
        private CitationRegistry $citations,
        private EmptyAnswerRescuer $rescuer,
        private ChatTurnLock $turnLock,
        private LoggerInterface $logger,
        #[Autowire('%env(float:ada:ADA_STREAMING_FLUSH_INTERVAL)%')]
        private float $flushInterval,
        // caps a single completion so a reasoning model that never emits a stop token can't run forever
        // and keep a chat worker, and the conversation's lock, for itself.
        #[Autowire('%env(int:ada:ADA_MAX_OUTPUT_TOKENS)%')]
        private int $maxOutputTokens = 4096,
        // not env-configurable on purpose: an internal throttle for the cancellation poll,
        // not a user-facing tuning knob (unlike flushInterval); 0.0 makes tests deterministic
        private float $cancelCheckInterval = 0.3,
        #[Autowire('%kernel.secret%')]
        private string $cacheKeySecret = '',
    ) {
    }

    /**
     * Model options are applied here rather than through the bundle's native per-model
     * options channel (`model: {name, options}`): the vendor merges them as
     * `array_merge($model->getOptions(), $callOptions)` (Provider::invoke), so call options
     * always win — a per-model `max_tokens` would be silently ignored.
     *
     * @param string|null $reasoningMode the conversation's pick; null, or a mode the model no
     *                                   longer declares, falls back to the default (first) one
     *
     * @return array<string, mixed>
     */
    private function callOptions(Tier $tier, ?string $reasoningMode, int $conversationId): array
    {
        $options = $tier->callOptions([
            'stream' => true,
            'max_tokens' => $this->maxOutputTokens,
            'prompt_cache_key' => PromptCacheKey::for($this->cacheKeySecret, $conversationId),
        ], $reasoningMode);

        // forced last: quota metering depends on usage being reported in the stream,
        // and the generic OpenAI-compatible bridge omits it unless asked
        $options['stream_options'] = ['include_usage' => true];

        return $options;
    }

    /**
     * @return list<Step> the steps so far, kept for a client that reloads while the turn runs
     */
    private function keepRunningSteps(int $conversationId, string $streamId): array
    {
        $steps = $this->steps->steps();
        $this->runningTurns->save($conversationId, $streamId, $steps);

        return $steps;
    }

    /**
     * @param list<Step> $earlierSteps what the turn showed before it stopped on an approval: its steps go on from them
     *
     * @return StreamedAssistantResult|null the result on success (text may be empty when the
     *                                      agent only executed tools);
     *                                      null if an error occurred (the error has already been
     *                                      persisted and published — the caller must return)
     */
    public function stream(Conversation $conversation, int $userId, MessageBag $messages, string $streamId, ?\Closure $beforeFirstRound = null, array $earlierSteps = []): ?StreamedAssistantResult
    {
        $conversationId = $conversation->getId();
        \assert(null !== $conversationId);

        // clear any stale flag left by a crashed/finished earlier turn on this conversation
        $this->cancellation->clear($conversationId);
        // same for a fingerprint a broken earlier turn never drained
        $this->fingerprints->reset();
        $turnStartedAt = hrtime(true);

        // resolved once: reused below for the agent lookup and every log context (an
        // unconfigured/removed stored tier name falls back to the default tier)
        $tier = $this->configuredTiers->resolveFor($conversation);
        $callOptions = $this->callOptions($tier, $conversation->getReasoning(), $conversationId);
        $reasoningMode = $tier->reasoning?->resolve($conversation->getReasoning())->name;

        // the turn flushes its ChatMessage rows regardless of outcome, so this rides along —
        // no out-of-band write, no stale unread badge. See Conversation::markExposure().
        $conversation->markExposure($tier->privacy);

        $this->logger->debug('Assistant turn started.', [
            'conversation_id' => $conversationId,
            'model_tier' => $tier->name,
            'reasoning_mode' => $reasoningMode,
            'history_messages' => \count($messages->getMessages()),
            'surface' => $conversation->getSurface()->value,
        ]);

        for ($attempt = 1;; ++$attempt) {
            $accumulatedText = '';
            $reasoningText = '';
            // a replayed attempt starts its list over, like the rest of the turn's state
            $this->steps->begin($userId, $conversationId, $streamId, $earlierSteps);
            $this->citations->reset();
            $this->citations->carry(ToolRounds::replayedSources($messages));
            // text emitted before a tool call ("let me check the weather…") is narration, not
            // the answer — kept apart so the deliverable is only what the model writes after
            // its last tool call (see StreamedAssistantResult)
            /** @var list<string> $preambles */
            $preambles = [];
            /** @var list<string> $toolNames */
            $toolNames = [];
            $toolCallCount = 0;
            $lastPublishedAt = microtime(true);
            $lastCancelCheckAt = microtime(true);
            $flushInterval = $this->flushInterval;

            // single-bubble morph state: one assistant bubble per turn
            $bubbleOpen = false;
            $toolActive = false;
            $cancelled = false;
            $toolCallLimitHit = false;
            $reasoningIndicatorShown = false;
            // a ThinkingDelta not yet followed by its ThinkingComplete
            $thinkingStreamed = false;
            // reasoning progress deliberately excluded: a replay may discard it, but must never
            // risk duplicating tokens the user has already seen
            $visibleStreamed = false;
            $streamIncomplete = false;

            // routes an inline <think> block (vLLM/Ollama put it in `content`, not in the
            // reasoning SSE field) to the reasoning channel instead of the answer
            $thinkFilter = new ThinkTagFilter();

            // published once per reasoning stretch: the indicator animates in CSS, so
            // re-rendering identical markup on every thinking delta only costs Mercure frames
            $publishReasoning = function () use ($tier, $reasoningMode, $userId, $conversationId, $streamId, &$bubbleOpen, &$toolActive, &$reasoningIndicatorShown, &$accumulatedText, &$lastPublishedAt): void {
                if ($reasoningIndicatorShown) {
                    return;
                }
                $reasoningIndicatorShown = true;
                $steps = $this->steps->openReasoning() ? $this->keepRunningSteps($conversationId, $streamId) : null;

                if (!$bubbleOpen) {
                    $this->streamPublisher->startAssistantStream($userId, $conversationId, $streamId, $accumulatedText, 'reasoning', true, $tier->name, $reasoningMode, $steps);
                    $bubbleOpen = true;
                } else {
                    $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, $accumulatedText, false, 'reasoning', [], true, null, $steps);
                }

                // makes the first visible token force a publish, clearing the indicator
                $toolActive = true;
                $lastPublishedAt = microtime(true);
            };

            try {
                // we persist ourselves: the vendor Runner republishes every round's deltas, but
                // not through a channel Ada can hook incremental Mercure publishing onto
                $agent = $this->agentFactory->agentFor($tier);
                // once: what it did (a call the user approved, run in the model's place) is in $messages for a replayed attempt
                if (null !== $beforeFirstRound) {
                    [$prelude, $beforeFirstRound] = [$beforeFirstRound, null];
                    $prelude();
                    // a call of the turn like the others: an answer left empty after it is asked for once more
                    ++$toolCallCount;
                }
                // clone: vendor input processors mutate the MessageBag in place since ai-agent 0.10,
                // and this loop can call the agent twice (transport-error retry) with the same $messages
                // kept: the Runner appends every round to it, so afterwards it is the whole transcript
                // (only while input processors edit the bag in place instead of replacing it)
                $transcript = clone $messages;
                $execution = $agent->call($transcript, $callOptions);

                // the terminal Update\Result, carrying the metadata (finish_reason, token_usage,
                // sources) aggregated over every round — null if the turn was cancelled or broke
                // off before Execution\Runner ever reached it (see extractSources() below)
                $finalResult = null;

                try {
                    foreach ($execution as $update) {
                        if ($update instanceof UpdateResult) {
                            $finalResult = $update->getResult();

                            continue;
                        }

                        if (!$update instanceof Progress || Progress::STAGE_DELTA !== $update->getStage()) {
                            // 'model_request' (round start) and 'tool_call' (execution, after the
                            // round's deltas) carry nothing this loop needs — ToolCallStart below,
                            // arriving as a 'delta' update like every other delta, is the earliest
                            // and only signal Ada acts on
                            continue;
                        }

                        $delta = $update->getPayload();

                        // throttled like the flush below: a cache read per delta would be wasteful
                        $now = microtime(true);
                        if ($now - $lastCancelCheckAt >= $this->cancelCheckInterval) {
                            $lastCancelCheckAt = $now;
                            $this->turnLock->refresh();
                            if ($this->cancellation->isRequested($conversationId)) {
                                $cancelled = true;
                                // aborts the HTTP response too: breaking alone would leave the provider generating
                                $execution->cancel();

                                break;
                            }
                        }

                        if ($delta instanceof ToolCallStart) {
                            // a tool round re-enters the model with a fresh completion that may
                            // reopen its own <think> block, so fold what the filter holds and re-arm
                            $flushed = $thinkFilter->finish();
                            $reasoningText .= $flushed['reasoning'];
                            $accumulatedText .= $flushed['text'];
                            $thinkFilter->reset();

                            // whatever text came before this call is a preamble, not the answer — set it aside
                            if ('' !== $accumulatedText) {
                                $preambles[] = $accumulatedText;
                                $accumulatedText = '';
                            }

                            $toolNames[] = $delta->getName();
                            ++$toolCallCount;
                            $steps = $this->steps->closeReasoning() ? $this->keepRunningSteps($conversationId, $streamId) : null;
                            // application-log trace only; the Mercure bubble morphs past this state, so nothing else records it
                            $this->logger->debug('Tool call started.', ['tool' => $delta->getName(), 'conversation_id' => $conversationId]);

                            if (!$bubbleOpen) {
                                $this->streamPublisher->startAssistantStream($userId, $conversationId, $streamId, $accumulatedText, $delta->getName(), '' !== $reasoningText, $tier->name, $reasoningMode, $steps);
                                $bubbleOpen = true;
                            } else {
                                $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, $accumulatedText, false, $delta->getName(), [], '' !== $reasoningText, null, $steps);
                            }
                            $toolActive = true;
                            $reasoningIndicatorShown = false;
                            $visibleStreamed = true;

                            continue;
                        }

                        if ($delta instanceof ThinkingDelta) {
                            $reasoningText .= $delta->getThinking();
                            $thinkingStreamed = true;
                            $publishReasoning();

                            continue;
                        }

                        // some backends (e.g. Scaleway) only deliver the full block here, without prior deltas
                        if ($delta instanceof ThinkingComplete) {
                            if ('' === $reasoningText) {
                                $reasoningText = $delta->getThinking();
                            }
                            // a block that never streamed still happened: a step with no duration
                            if (!$thinkingStreamed && $this->steps->openReasoning()) {
                                $this->steps->closeReasoning();
                            }
                            $thinkingStreamed = false;

                            // deliberately no publish: the content is still empty here, so the
                            // bubble would blank out; the tool→text transition or the finalization
                            // below publishes the next state

                            continue;
                        }

                        if (!$delta instanceof TextDelta) {
                            continue;
                        }

                        $raw = (string) $delta;

                        // some openai-compatible backends (scaleway/vllm) emit a leading empty delta; opening the bubble on it would blank the typing indicator and suppress a following ThinkingDelta
                        if ('' === $raw) {
                            continue;
                        }

                        $split = $thinkFilter->push($raw);

                        if ('' !== $split['reasoning']) {
                            $reasoningText .= $split['reasoning'];
                            $publishReasoning();
                        }

                        $text = $split['text'];
                        // the filter is still holding an ambiguous head, or this delta was pure reasoning
                        if ('' === $text) {
                            continue;
                        }

                        $accumulatedText .= $text;
                        $visibleStreamed = true;
                        $reasoningIndicatorShown = false;
                        $steps = $this->steps->closeReasoning() ? $this->keepRunningSteps($conversationId, $streamId) : null;

                        if (!$bubbleOpen) {
                            $this->streamPublisher->startAssistantStream($userId, $conversationId, $streamId, $accumulatedText, null, '' !== $reasoningText, $tier->name, $reasoningMode, $steps);
                            $bubbleOpen = true;
                            $lastPublishedAt = microtime(true);

                            continue;
                        }

                        if ($toolActive || null !== $steps) {
                            $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, $accumulatedText, false, null, [], '' !== $reasoningText, null, $steps);
                            $toolActive = false;
                            $lastPublishedAt = microtime(true);

                            continue;
                        }

                        // back off as text grows: each flush re-renders the whole bubble, O(length)
                        $len = \strlen($accumulatedText);
                        $interval = $len < 2048 ? $flushInterval
                                  : ($len < 8192 ? 0.20 : 0.40);
                        $now = microtime(true);
                        if ($now - $lastPublishedAt >= $interval) {
                            $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, $accumulatedText, false, null, [], '' !== $reasoningText);
                            $lastPublishedAt = $now;
                        }
                    }
                } catch (IncompleteStreamException|MaxIterationsExceededException|MaxOutputTokensException|\JsonException $e) {
                    // the provider dropped the connection before its terminal event,
                    // Execution\Runner hit its tool-call ceiling mid-turn (the configuration's
                    // advanced.max_tool_calls, enforced in streaming too since ai-agent 0.13), or
                    // a native bridge reports the output cap as an exception where the generic
                    // one ends the stream on a "length" finish reason.
                    // With nothing usable accumulated, let the outer catch replay or report it;
                    // otherwise keep what was streamed rather than throwing a complete-enough
                    // answer away.
                    if ('' === $accumulatedText) {
                        throw $e;
                    }

                    $streamIncomplete = true;
                    $toolCallLimitHit = $e instanceof MaxIterationsExceededException;
                    $this->logger->warning(
                        match (true) {
                            $toolCallLimitHit => 'Assistant turn stopped: tool-call limit reached; keeping the partial answer.',
                            $e instanceof \JsonException => 'AI stream sent a malformed chunk; keeping the partial answer.',
                            $e instanceof MaxOutputTokensException => 'AI answer reached its output cap; keeping the partial answer.',
                            default => 'AI stream ended without a finish reason; keeping the partial answer.',
                        },
                        [
                            'conversation_id' => $conversationId,
                            'model_tier' => $tier->name,
                            'text_length' => \strlen($accumulatedText),
                            'error' => $e->getMessage(),
                        ],
                    );
                }

                // fold whatever the filter still holds: a trailing ambiguous head is literal
                // text, an unterminated <think> block is reasoning
                $flushed = $thinkFilter->finish();
                $reasoningText .= $flushed['reasoning'];
                $accumulatedText .= $flushed['text'];

                if ($cancelled) {
                    $this->logger->info('Assistant turn stopped by user request.', [
                        'conversation_id' => $conversationId,
                    ]);
                }

                // some Scaleway-hosted reasoning models occasionally fail to switch their SSE
                // delta from reasoning to content and leak the real answer inside the reasoning
                // stream itself, after their own end-of-thought marker — recover it rather than
                // finalizing the turn as reasoning-only
                if ('' === $accumulatedText && '' !== $reasoningText) {
                    [$reasoningText, $accumulatedText] = self::splitReasoningLeak($reasoningText);
                }

                // the model ran its tools and then wrote nothing: ask once more, without tools, for the answer
                if ('' === $accumulatedText && !$cancelled && !$streamIncomplete && $toolCallCount > 0) {
                    $rescued = $this->rescuer->rescue($tier, $transcript, $callOptions);
                    $this->logger->warning('Empty final answer; asked once more without tools.', [
                        'conversation_id' => $conversationId,
                        'model_tier' => $tier->name,
                        'tool_calls' => $toolCallCount,
                        'recovered' => '' !== $rescued,
                    ]);
                    $accumulatedText = $rescued;
                }

                // sources live on the terminal Update\Result's metadata, reached only once
                // Execution\Runner finishes every round — a cancelled/partial turn never gets
                // one, and extractSources() degrades to the replayed ones on null; only what the answer cites is kept
                $readSources = $this->extractSources($finalResult);
                $sources = CitedSources::filter($accumulatedText, $readSources);
                $this->steps->closeReasoning();
                $steps = $this->steps->steps();
                $durationMs = (int) round((hrtime(true) - $turnStartedAt) / 1_000_000);

                // promoted out-of-band by the vendor's own metadata listener (like token_usage below);
                // 'stop' = normal end, 'length' = truncated by max_tokens, 'tool_calls' = cut mid-turn.
                // null when the stream was cut short (cancel/tool-call limit/incomplete stream):
                // none of those ever reach the terminal Update\Result that would carry it.
                $finishReasonMeta = $finalResult?->getMetadata()->get('finish_reason');
                $finishReason = $finishReasonMeta instanceof FinishReason ? $finishReasonMeta->getRaw() : null;

                $usage = $finalResult?->getMetadata()->get('token_usage');
                $promptTokens = $usage instanceof TokenUsageInterface ? ($usage->getPromptTokens() ?? 0) : 0;
                $completionTokens = $usage instanceof TokenUsageInterface ? ($usage->getCompletionTokens() ?? 0) : 0;
                // prompt_tokens_details.cached_tokens, already parsed by the generic bridge's
                // TokenUsageExtractor — on a multi-round turn this describes the last completion
                // only, which is also the largest one
                $cachedTokens = $usage instanceof TokenUsageInterface ? ($usage->getCachedTokens() ?? 0) : 0;
                // the totals above add up every round; only the last request says how full the context is
                $lastRound = $usage instanceof TokenUsageInterface ? self::lastRound($usage) : null;
                $contextTokens = null !== $lastRound ? ($lastRound->getPromptTokens() ?? 0) + ($lastRound->getCompletionTokens() ?? 0) : 0;
                $usagePayload = $usage instanceof TokenUsageInterface ? [
                    'prompt_tokens' => $promptTokens,
                    'completion_tokens' => $completionTokens,
                    'cached_tokens' => $cachedTokens,
                    'context_tokens' => $contextTokens,
                ] : null;

                if ('' !== $accumulatedText) {
                    $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, $accumulatedText, true, null, $sources, '' !== $reasoningText, null, $steps, $usagePayload);
                } elseif ('' !== $reasoningText) {
                    // reasoning-only turn: no visible answer, but the reasoning itself is worth keeping
                    // instead of silently dropping the whole turn (the SPA shows a fallback note, see AssistantMessage.vue)
                    $budgetExhausted = 'length' === $finishReason;

                    if (!$bubbleOpen) {
                        // a lone ThinkingComplete with no deltas never opened one, and without this
                        // the typing indicator would survive forever
                        $this->streamPublisher->startAssistantStream($userId, $conversationId, $streamId, '', 'reasoning', true, $tier->name, $reasoningMode);
                        $bubbleOpen = true;
                    }

                    $this->streamPublisher->updateAssistantStream($userId, $conversationId, $streamId, '', true, null, $sources, true, $budgetExhausted ? 'length' : null, $steps, $usagePayload);

                    if ($budgetExhausted) {
                        // actionable, unlike the generic case: raise the cap or turn reasoning off
                        $this->logger->warning('Assistant turn spent its entire output budget on reasoning.', [
                            'conversation_id' => $conversationId,
                            'model_tier' => $tier->name,
                            'max_output_tokens' => $this->maxOutputTokens,
                        ]);
                    } else {
                        $this->logger->info('Assistant turn produced reasoning only, no visible answer.', [
                            'conversation_id' => $conversationId,
                            'model_tier' => $tier->name,
                            'finish_reason' => $finishReason,
                        ]);
                    }
                } elseif ($bubbleOpen) {
                    $this->streamPublisher->removeAssistantStream($userId, $conversationId, $streamId);

                    if ([] !== $preambles) {
                        // the model narrated its plan across tool calls but never wrote a final
                        // answer — a likely sign it needs a stronger model tier for this task
                        $this->logger->warning('Assistant turn ended with tool-call preambles but no final answer.', [
                            'conversation_id' => $conversationId,
                            'model_tier' => $tier->name,
                            'finish_reason' => $finishReason,
                            'preamble_count' => \count($preambles),
                        ]);
                    } else {
                        $this->logger->info('Assistant turn produced no text output.', [
                            'conversation_id' => $conversationId,
                        ]);
                    }
                } else {
                    $this->streamPublisher->clearTyping($userId, $conversationId);
                    $this->logger->info('Assistant turn produced no text output.', [
                        'conversation_id' => $conversationId,
                    ]);
                }

                // what the turn read goes back with its answer on the next ones
                // the user's message, which a turn resumed after an approval does not end on (ApprovalResumption)
                $asked = array_find(array_reverse($messages->getMessages()), static fn (MessageInterface $message): bool => $message instanceof UserMessage) ?? array_last($messages->getMessages());
                $toolRounds = null === $asked ? [] : ToolRounds::fromTranscript($transcript, $asked);

                $streamResult = new StreamedAssistantResult($accumulatedText, $promptTokens, $completionTokens, $sources, $reasoningText, $preambles, $finishReason, $cachedTokens, $tier->name, $reasoningMode, $steps, $durationMs, $contextTokens, $toolRounds, array_values(array_map(
                    static fn (array $s): array => ['index' => $s['index'], 'reference' => $s['reference'], 'name' => $s['name'], 'host' => $s['host']],
                    array_filter($readSources, fn (array $s): bool => $this->citations->isFresh($s['reference'])),
                )));

                // recorded by PromptFingerprintRoundProcessor on this turn's first round; null
                // when the turn never reached a completion with resolved tools
                $fingerprint = $this->fingerprints->take();
                $prefixChanges = null !== $fingerprint ? $this->fingerprintStore->compareAndRemember($conversationId, $fingerprint) : [];

                $this->logger->info('Assistant turn finished.', [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'tool_calls' => $toolCallCount,
                    'tools' => $toolNames,
                    'finish_reason' => $finishReason,
                    'stream_incomplete' => $streamIncomplete,
                    'final_text_length' => \strlen($accumulatedText),
                    'preamble_lengths' => array_map(mb_strlen(...), $preambles),
                    'prompt_tokens' => $promptTokens,
                    'cached_tokens' => $cachedTokens,
                    // a mid-conversation drop means something mutated the prompt prefix
                    'cache_hit_ratio' => $streamResult->cacheHitRatio(),
                    'prefix_fingerprint' => $fingerprint?->summary(),
                ]);

                if ([] !== $prefixChanges) {
                    // a fold shows up as ['Memory', 'history'] and a skill unlock as ['tools'];
                    // anything else is a prefix mutation worth chasing
                    $this->logger->warning('Prompt prefix changed since the previous turn.', [
                        'conversation_id' => $conversationId,
                        'changed' => $prefixChanges,
                        'cache_hit_ratio' => $streamResult->cacheHitRatio(),
                    ]);
                }

                $rewritten = $this->fingerprints->takeRewritten();
                if ([] !== $rewritten) {
                    // nothing ahead of a round's new tool results should move: the tools taken from a
                    // model that ignored the final-answer request show up as ['tools']
                    $this->logger->warning('Prompt prefix changed between two rounds of the turn.', [
                        'conversation_id' => $conversationId,
                        'model_tier' => $tier->name,
                        'changed' => $rewritten,
                        'cache_hit_ratio' => $streamResult->cacheHitRatio(),
                    ]);
                }

                return $streamResult;
            } catch (MaxIterationsExceededException $e) {
                $errorMsg = 'I got stuck repeating an action and stopped to avoid overloading the service. Please rephrase your request or try again.';
                $steps = TurnStepCollector::toolCalls($this->steps->steps());
                $this->logger->warning('Agent tool-call loop exceeded max iterations.', [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'error' => $e->getMessage(),
                    // what the turn spent its rounds on: the quickest way to tell a model that never
                    // delegated from one whose delegations failed, or a re-read loop
                    'tool_calls' => \count($steps),
                    'tools' => array_column($steps, 'tool'),
                    // Sentry's Monolog handler only attaches a stack trace when it finds a
                    // Throwable under this exact key
                    'exception' => $e,
                ]);
                $this->errorRecorder->record($conversation, $errorMsg);
                $this->streamPublisher->publishError($userId, $conversationId, $errorMsg, $streamId, tierName: $tier->name);

                return null;
            } catch (RateLimitExceededException $e) {
                $errorMsg = 'The AI service is temporarily overloaded. Please try again in a few moments.';
                $this->logger->warning('AI rate limit exceeded.', [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'retry_after' => $e->getRetryAfter(),
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $this->errorRecorder->record($conversation, $errorMsg);
                $this->streamPublisher->publishError($userId, $conversationId, $errorMsg, $streamId, tierName: $tier->name);

                return null;
            } catch (MaxOutputTokensException|ExceedContextSizeException $e) {
                // neither is the service failing: the same request would end the same way
                $errorMsg = $e instanceof MaxOutputTokensException
                    ? 'The answer reached its length limit before any of it was written. Try a lighter reasoning level, or ask for less at once.'
                    : 'This conversation has grown too long for the model. Start a new one, or pick a model with a larger context.';
                $this->logger->warning($e instanceof MaxOutputTokensException ? 'AI answer reached its output cap before any text.' : 'AI request exceeded the context window of the model.', [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'max_tokens' => $callOptions['max_tokens'] ?? null,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $this->errorRecorder->record($conversation, $errorMsg);
                $this->streamPublisher->publishError($userId, $conversationId, $errorMsg, $streamId, tierName: $tier->name);

                return null;
            } catch (TransportExceptionInterface|IncompleteStreamException|\JsonException $e) {
                // Symfony's RetryableHttpClient never sees an idle-timeout chunk (it short-circuits
                // straight to the consumer), so this is the only layer that can retry it. Replay once,
                // but only if nothing visible has reached the user yet — a mid-stream stall must not
                // risk duplicating tokens already shown, so it falls through to the error branch
                // below. Reasoning-only progress does not count: nothing of it was rendered.
                if ($attempt < self::MAX_STREAM_ATTEMPTS && !$visibleStreamed) {
                    $this->logger->warning('AI stream transport error before any output; replaying.', [
                        'conversation_id' => $conversationId,
                        'model_tier' => $tier->name,
                        'attempt' => $attempt,
                        'error_class' => $e::class,
                        'error' => $e->getMessage(),
                        'exception' => $e,
                    ]);
                    usleep(self::STREAM_RETRY_BACKOFF_US);

                    continue;
                }

                $errorMsg = $e instanceof \JsonException
                    ? 'An error occurred while communicating with the AI service.'
                    : 'The AI service took too long to respond. Please try again.';
                $this->logger->error('AI service call failed.', [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'attempt' => $attempt,
                    'error_class' => $e::class,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                    'exception' => $e,
                ]);
                $this->errorRecorder->record($conversation, $errorMsg);
                $this->streamPublisher->publishError($userId, $conversationId, $errorMsg, $streamId, tierName: $tier->name);

                return null;
            } catch (\Throwable $e) {
                $errorMsg = 'An error occurred while communicating with the AI service.';
                $context = [
                    'conversation_id' => $conversationId,
                    'model_tier' => $tier->name,
                    'error_class' => $e::class,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                    'exception' => $e,
                ];
                if (null !== $e->getPrevious()) {
                    $context['caused_by'] = $e->getPrevious()::class.': '.$e->getPrevious()->getMessage();
                }
                $this->logger->error('AI service call failed.', $context);
                $this->errorRecorder->record($conversation, $errorMsg);
                $this->streamPublisher->publishError($userId, $conversationId, $errorMsg, $streamId, tierName: $tier->name);

                return null;
            }
        }
    }

    /**
     * @return array{0: string, 1: string} [reasoning, recoveredText] — recoveredText is '' when no marker was found
     */
    private static function splitReasoningLeak(string $reasoning): array
    {
        foreach (self::REASONING_LEAK_MARKERS as $marker) {
            $pos = mb_strripos($reasoning, $marker);
            if (false === $pos) {
                continue;
            }

            $tail = trim(mb_substr($reasoning, $pos + mb_strlen($marker)));
            if ('' !== $tail) {
                return [mb_substr($reasoning, 0, $pos), $tail];
            }
        }

        return [$reasoning, ''];
    }

    private static function lastRound(TokenUsageInterface $usage): ?TokenUsageInterface
    {
        while ($usage instanceof TokenUsageAggregation) {
            $usages = $usage->getTokenUsages();
            if ([] === $usages) {
                return null;
            }
            $usage = $usages[array_key_last($usages)];
        }

        return $usage;
    }

    /**
     * Ordered by citation number: what the tools handed the model keeps the "[n]" it was given, a
     * source no tool numbered (weather's provider, an RSS entry cut from the list) comes after. The
     * sources of the replayed rounds are there too: the answer may cite what an earlier turn read.
     *
     * @return list<array{name: string, reference: string, snippet: string, index: int, host: string}>
     */
    private function extractSources(?ResultInterface $result): array
    {
        $numbered = array_map(static fn (array $s): array => $s + ['snippet' => ''], $this->citations->carried());
        $collection = $result?->getMetadata()->get('sources');

        $seen = [];
        $unnumbered = [];
        foreach ($collection instanceof SourceCollection ? $collection : [] as $source) {
            $ref = $source->getReference();
            if ('' === $ref || isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            $snippet = $source->getContent();
            if (\strlen($snippet) > 200) {
                $snippet = mb_substr($snippet, 0, 197).'…';
            }
            $host = parse_url($ref, \PHP_URL_HOST);
            $entry = [
                'name' => $source->getName(),
                'reference' => $ref,
                'snippet' => $snippet,
                'host' => \is_string($host) ? (preg_replace('/^www\./', '', $host) ?? $host) : '',
            ];

            $index = $this->citations->indexOf($ref);
            if (null === $index) {
                $unnumbered[] = $entry;
            } else {
                $numbered[$index] = ['index' => $index] + $entry;
            }
        }

        ksort($numbered);
        $next = [] === $numbered ? 1 : max(array_keys($numbered)) + 1;
        foreach ($unnumbered as $entry) {
            $numbered[$next] = ['index' => $next] + $entry;
            ++$next;
        }

        return array_values(array_map(
            static fn (array $e): array => ['name' => $e['name'], 'reference' => $e['reference'], 'snippet' => $e['snippet'], 'index' => $e['index'], 'host' => $e['host']],
            $numbered,
        ));
    }
}
