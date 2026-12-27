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

use App\Ai\History\ToolRounds;
use App\Ai\Round\Attribute\AsRoundProcessor;
use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Tool\Support\ToolMetadata;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * delegate_task is withheld wherever it would not run on a cheaper tier (DelegationPolicy), a fact of
 * the conversation: the block of tools is the same on every round of every turn.
 *
 * A scheduled turn that reads its sources itself re-sends everything it read on every round, at its
 * own tier's price; asking it to delegate was not enough. Past advanced.subagent.direct_reads heavy
 * reads (ToolMetadata::$bulkRead) those calls are refused when they are made
 * (App\EventListener\DirectReadBudgetListener), like a delegation past its limit is by the tool
 * itself. Neither schema is taken away mid-turn: the tools are the head of the prompt a provider
 * caches on, and a changed block re-reads the whole request. Once reading and delegating are both
 * spent the model is asked for its answer, instead of being sent into refusals it cannot recover from.
 *
 * Priority -64: after the sub-task filter (-63), before the final-round guard and the context budget.
 */
#[AsRoundProcessor(priority: -64)]
final class DelegationRoundProcessor implements RoundProcessorInterface, ResetInterface
{
    private bool $logged = false;

    public function __construct(
        private readonly DelegationPolicy $policy,
        private readonly SubagentScope $scope,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_SUBAGENT_DIRECT_READS)%')]
        private readonly int $directReads = 3,
    ) {
    }

    // the worker outlives a turn: without this the budget line would be logged once per worker, not once per turn
    public function reset(): void
    {
        $this->logged = false;
    }

    public function process(Round $round): void
    {
        $options = $round->getOptions();
        $tools = $options['tools'] ?? null;
        if (!\is_array($tools)) {
            return;
        }

        $names = array_map(static fn (Tool $tool): string => $tool->getName(), $tools);
        if (!\in_array('delegate_task', $names, true)) {
            return;
        }

        // a chat, or a sub-task that would run on the conversation's own tier, saves nothing by delegating
        if (!$this->policy->isAvailable()) {
            $this->withhold($round, ['delegate_task' => true]);

            return;
        }

        if (!$this->policy->limitsDirectReads() || !$this->scope->isDelegationExhausted()) {
            return;
        }

        $bulk = [];
        foreach ($tools as $tool) {
            if (ToolMetadata::fromTool($tool)->bulkRead) {
                $bulk[$tool->getName()] = true;
            }
        }

        $reads = 0;
        foreach ($round->getMessageBag()->getMessages() as $message) {
            if ($message instanceof ToolCallMessage && !ToolRounds::isReplayed($message) && isset($bulk[$message->getToolCall()->getName()])) {
                ++$reads;
            }
        }

        if ([] === $bulk || $reads < $this->directReads) {
            return;
        }

        if (!$this->logged) {
            $this->logged = true;
            $this->logger->info('Reading and delegating are both spent; asking the scheduled turn for its answer.', ['reads' => $reads, 'direct_reads' => $this->directReads]);
        }

        FinalRoundRoundProcessor::askForFinalAnswer($round);
    }

    /**
     * @param array<string, true> $names
     */
    private function withhold(Round $round, array $names): void
    {
        $round->filterTools(static fn (Tool $tool): bool => !isset($names[$tool->getName()]));
    }
}
