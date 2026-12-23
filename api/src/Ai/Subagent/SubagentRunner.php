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

namespace App\Ai\Subagent;

use App\Ai\AgentFactory;
use App\Ai\ConversationContext;
use App\Ai\PromptCacheKey;
use App\Ai\Reasoning\ThinkTagFilter;
use App\Ai\Tier\Tier;
use App\Enum\UsageSource;
use App\Quota\TokenQuotaManager;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs one delegated sub-task: a blocking, non-streaming turn on an existing agent tier, fed a
 * brand-new MessageBag so none of the parent conversation's history — and none of the sub-task's
 * own intermediate tool dumps — crosses over. Only the final text comes back.
 *
 * The sub-agent is a regular ai.agent.<tier>, so it keeps the whole processor chain (system
 * prompt, user memory, skill catalog, tool gating, context budget). What makes it a *sub*-agent
 * is SubagentScope being open for the duration: see SubagentToolFilterRoundProcessor and
 * SubagentContextInputProcessor.
 */
final readonly class SubagentRunner
{
    public function __construct(
        private AgentFactory $agentFactory,
        private SubagentScope $scope,
        private SubagentUsageCollector $usage,
        private ConversationContext $conversationContext,
        private TokenQuotaManager $tokenQuotaManager,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_SUBAGENT_MAX_OUTPUT_TOKENS)%')]
        private int $maxOutputTokens = 2048,
        #[Autowire('%kernel.secret%')]
        private string $cacheKeySecret = '',
    ) {
    }

    public function run(string $task, Tier $tier): SubagentResult
    {
        $agent = $this->agentFactory->agentFor($tier);

        // mirrors AssistantStreamer::callOptions() minus the streaming keys — a non-streaming
        // completion reports its usage natively, so stream_options is neither needed nor valid
        $conversationId = $this->conversationContext->get()?->getId();
        $options = [
            'max_tokens' => $this->maxOutputTokens,
            ...(null !== $conversationId ? ['prompt_cache_key' => PromptCacheKey::for($this->cacheKeySecret, $conversationId, 'subtask')] : []),
            ...$tier->options,
        ];

        // a sub-task does not think: it runs on the mode marked "internal": true (or the default
        // one), whatever the user picked for the conversation — exactly like a title or a memory
        // fold. A thinking trace would swallow the whole subagent output budget and the turn
        // would come back with a reasoning-only, empty report. Merged last so it outranks a
        // reasoning knob left in the model's own base options.
        if (null !== $tier->reasoning) {
            $options = [...$options, ...$tier->reasoning->internal()->options];
        }

        $this->usage->reset();
        $this->scope->enter($tier);

        try {
            // Agent::call() returns a lazy Execution since ai-agent 0.13: nothing runs — no
            // input/round processor, no HTTP call — until it is consumed. getResult() must
            // happen inside this try, or the whole sub-task executes after scope->leave() below
            // has already closed it, silently disabling SubagentToolFilterRoundProcessor's
            // cancellation checkpoint, iteration/deadline budget and read-only toolset, and
            // SubagentContextInputProcessor's "# Delegated Task Execution" section.
            $result = $agent->call(new MessageBag(Message::ofUser($task)), $options)->getResult();
        } catch (\Throwable $e) {
            // the tokens were spent whatever the outcome — a cancelled or failed sub-task used to
            // be free (mirrors ConversationRunner::scheduledTaskFailure)
            $this->meter($tier, ...$this->usage->drain());

            throw $e;
        } finally {
            $this->scope->leave();
        }

        [$promptTokens, $completionTokens, $cachedTokens] = $this->usage->drain();

        // no per-invocation event reached the collector (no event dispatcher on the platform, a
        // test double bypassing it): fall back to what the final completion carries itself
        if (0 === $promptTokens && 0 === $completionTokens) {
            [$promptTokens, $completionTokens, $cachedTokens] = self::usageOf($result);
        }

        $this->meter($tier, $promptTokens, $completionTokens, $cachedTokens);

        $content = $result->getContent();
        $text = \is_string($content) ? $content : '';

        // a model that inlines its chain of thought in <think> tags would otherwise hand the
        // trace to the delegating agent as if it were the report (same guard as OneShotLlm)
        $report = trim(ThinkTagFilter::splitCompleteText(trim($text))['text']);

        $this->logger->info('Delegated sub-task finished.', [
            'conversation' => $this->conversationContext->get()?->getId(),
            'model_tier' => $tier->name,
            'report_length' => mb_strlen($report),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
        ]);

        return new SubagentResult($report, $promptTokens, $completionTokens);
    }

    /**
     * Metered here rather than collected and drained by ConversationRunner: one moving part fewer,
     * and identical for a chat turn and a scheduled task.
     */
    private function meter(Tier $tier, int $promptTokens, int $completionTokens, int $cachedTokens): void
    {
        $owner = $this->conversationContext->get()?->getOwner();
        if (null === $owner) {
            return;
        }

        // a metering failure must not turn a usable report into a failed tool call, and must not
        // mask the exception the caller is already unwinding (this also runs on the error path)
        try {
            $this->tokenQuotaManager->recordUsage($owner, $promptTokens, $completionTokens, $tier, UsageSource::SUBTASK, $cachedTokens);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to meter a delegated sub-task; the tokens go uncounted.', [
                'model_tier' => $tier->name,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function usageOf(ResultInterface $result): array
    {
        $usage = $result->getMetadata()->get('token_usage');

        return $usage instanceof TokenUsageInterface
            ? [$usage->getPromptTokens() ?? 0, $usage->getCompletionTokens() ?? 0, $usage->getCachedTokens() ?? 0]
            : [0, 0, 0];
    }
}
