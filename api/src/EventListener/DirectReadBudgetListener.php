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

namespace App\EventListener;

use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Tool\Support\ToolMetadata;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A scheduled turn that can delegate reads advanced.subagent.direct_reads sources itself; a heavy
 * read (ToolMetadata::$bulkRead) past that is refused here rather than its schema taken out of the
 * request, which would change the block of tools mid-turn and cost the provider's cache of the
 * whole prompt. A sub-task reads as much as its own budget allows.
 */
#[AsEventListener]
final class DirectReadBudgetListener implements ResetInterface
{
    public const string REFUSAL = 'Your own reading calls are spent for this turn. Call `delegate_task` for what is left to read, or answer with what you already have.';

    private int $reads = 0;

    public function __construct(
        private readonly DelegationPolicy $policy,
        private readonly SubagentScope $scope,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(int:ada:ADA_SUBAGENT_DIRECT_READS)%')]
        private readonly int $directReads = 3,
    ) {
    }

    // the worker outlives a turn
    public function reset(): void
    {
        $this->reads = 0;
    }

    public function __invoke(ToolCallRequested $event): void
    {
        if ($this->scope->isActive() || !ToolMetadata::fromTool($event->getDefinition())->bulkRead) {
            return;
        }

        if (!$this->policy->limitsDirectReads() || !$this->policy->isAvailable()) {
            return;
        }

        if ($this->reads < $this->directReads) {
            ++$this->reads;

            return;
        }

        if ($this->reads === $this->directReads) {
            ++$this->reads;
            $this->logger->info('Direct read budget spent; the scheduled turn can only delegate or answer.', ['direct_reads' => $this->directReads]);
        }

        $event->deny(self::REFUSAL);
    }
}
