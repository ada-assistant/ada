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
 * delegate_task is withheld wherever it would not run on a cheaper tier (DelegationPolicy).
 *
 * A scheduled turn that reads its sources itself re-sends everything it read on every round, at its
 * own tier's price; asking it to delegate was not enough. Past advanced.subagent.direct_reads heavy
 * reads (ToolMetadata::$bulkRead), those tools are withheld, so the turn can only delegate or answer.
 * Once delegating is spent too, the turn is left with nothing to call: every tool goes and the
 * model is asked for its answer, instead of being sent into a refusal it cannot recover from.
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
            $this->withhold($round, $tools, ['delegate_task' => true]);

            return;
        }

        $bulk = [];
        foreach ($this->policy->limitsDirectReads() ? $tools : [] as $tool) {
            if (ToolMetadata::fromTool($tool)->bulkRead) {
                $bulk[$tool->getName()] = true;
            }
        }

        $delegationSpent = $this->scope->isDelegationExhausted();

        if ([] === $bulk) {
            if ($delegationSpent) {
                $this->withhold($round, $tools, ['delegate_task' => true]);
            }

            return;
        }

        $reads = 0;
        foreach ($round->getMessageBag()->getMessages() as $message) {
            if ($message instanceof ToolCallMessage && isset($bulk[$message->getToolCall()->getName()])) {
                ++$reads;
            }
        }

        if ($reads < $this->directReads) {
            if ($delegationSpent) {
                $this->withhold($round, $tools, ['delegate_task' => true]);
            }

            return;
        }

        if (!$this->logged) {
            $this->logged = true;
            $this->logger->info('Direct read budget spent; the scheduled turn can only delegate or answer.', [
                'reads' => $reads,
                'direct_reads' => $this->directReads,
            ]);
        }

        if ($delegationSpent) {
            $this->logger->info('Reading and delegating are both spent; asking the scheduled turn for its answer.', ['reads' => $reads]);
            FinalRoundRoundProcessor::askForFinalAnswer($round);

            return;
        }

        $this->withhold($round, $tools, $bulk);
    }

    /**
     * @param list<Tool>          $tools
     * @param array<string, true> $names
     */
    private function withhold(Round $round, array $tools, array $names): void
    {
        $options = $round->getOptions();
        $options['tools'] = array_values(array_filter($tools, static fn (Tool $tool): bool => !isset($names[$tool->getName()])));
        $round->setOptions($options);
    }
}
