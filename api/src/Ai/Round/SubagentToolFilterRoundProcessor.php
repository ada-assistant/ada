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

use App\Ai\ConversationContext;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentCancelledException;
use App\Ai\Subagent\SubagentScope;
use App\Tool\Support\ToolMetadata;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Everything that bounds a delegated sub-task, applied per round.
 *
 * It has to run per round rather than as a one-off setup in SubagentRunner because
 * ai-agent 0.13's Execution\Runner calls PlatformInterface::invoke() on every tool round-trip: a
 * restriction expressed once, in the options handed to the first call, does not survive —
 * Runner::exposeTools() re-derives $options['tools'] from the toolbox's full map on every round
 * unless something narrows it again each time (see RoundAwarePlatform's docblock).
 *
 * Which tools survive is each tool's own call, declared as ToolMetadata::$subagent and defaulting
 * to "allowed iff it needs no approval" — a sub-agent has nobody to ask. delegate_task (no
 * recursion), memory_save and notify_user opt out explicitly: they need no approval, but their
 * side effects belong to the main turn.
 *
 * Priority -63: after ToolGatingRoundProcessor (-60) and SkillScopedToolRoundProcessor (-62), so it
 * only ever sees tools that are set up and ordered (it filters, which keeps that order), and before
 * ContextBudgetRoundProcessor (-70), so the budget estimate counts the reduced set.
 */
#[AsRoundProcessor(priority: -63)]
final readonly class SubagentToolFilterRoundProcessor implements RoundProcessorInterface
{
    public function __construct(
        private SubagentScope $scope,
        private ConversationContext $conversationContext,
        private ChatCancellation $cancellation,
        private LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_SUBAGENT_MAX_TOOL_CALLS)%')]
        private int $maxToolCalls = 5,
    ) {
    }

    public function process(Round $round): void
    {
        if (!$this->scope->isActive()) {
            return;
        }

        // the parent's own cancellation poll is frozen for the whole blocking delegation, so this
        // is what keeps the Stop button alive — at sub-agent round granularity
        $conversationId = $this->conversationContext->get()?->getId();
        if (null !== $conversationId && $this->cancellation->isRequested($conversationId)) {
            throw new SubagentCancelledException('The delegated sub-task was stopped by the user.');
        }

        $options = $round->getOptions();

        // the primary tool-call limit: ai-agent 0.13's own maxToolCalls guard now bounds a
        // sub-agent too (each Agent::call() gets its own Runner and its own counter), but Ada's own
        // budget stays authoritative since it is lower (advanced.subagent.max_tool_calls, default
        // 5) than the vendor one (advanced.max_tool_calls, default 10 — sized for the main turn).
        // The deadline is the same idea in wall-clock terms — rounds say nothing about how long a
        // round takes, and the turn has a redelivery timeout to fit in (see SubagentScope). Both degrade the same
        // way: keep what was gathered, drop the tools so the model has to write its report now.
        $iteration = $this->scope->nextIteration();
        $timeExhausted = $this->scope->isTimeExhausted();

        if ($iteration > $this->maxToolCalls || $timeExhausted) {
            $this->logger->info('Delegated sub-task reached its budget; asking for a final answer.', [
                'conversation' => $conversationId,
                'reason' => $timeExhausted ? 'deadline' : 'tool_calls',
                'max_tool_calls' => $this->maxToolCalls,
                'elapsed_seconds' => round($this->scope->elapsedSeconds(), 1),
            ]);

            $this->strip($round, $options);

            return;
        }

        $tools = $options['tools'] ?? null;
        if (!\is_array($tools) || [] === $tools) {
            return;
        }

        $allowed = array_values(array_filter($tools, static fn (Tool $tool): bool => ToolMetadata::fromTool($tool)->allowsSubagent()));

        if ([] === $allowed) {
            $this->strip($round, $options);

            return;
        }

        $options['tools'] = $allowed;
        $round->setOptions($options);
    }

    /**
     * Removes the tools instead of emptying them: an empty array is serialized into the request
     * body verbatim by the generic ModelClient, and strict providers answer that with a 400.
     *
     * @param array<string, mixed> $options
     */
    private function strip(Round $round, array $options): void
    {
        unset($options['tools'], $options['tool_choice']);
        $round->setOptions($options);
    }
}
