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

use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The replacement for the per-round re-entrance ai-agent 0.12's Toolbox\AgentProcessor used to
 * give every input processor for free. Since ai-agent 0.13, Execution\Runner::run() invokes the
 * input processor chain exactly once per Agent::call() and then loops tool-calling rounds
 * internally, calling PlatformInterface::invoke() once per round with the live MessageBag (mutable
 * in place, already carrying every earlier round's tool results) and that round's own $options
 * (passed by value — safe to unset('tools') here without leaking into the next round).
 *
 * Crucially, Runner::run() resolves $options['tools'] itself, via exposeTools(), *after* the input
 * processor chain has already run — so an input processor's own filtering of $options['tools']
 * into a curated Tool[] list is silently discarded and replaced with the toolbox's full,
 * unfiltered map (exposeTools() only honours a flat list of tool *names*, in toolbox order).
 * PlatformInterface::invoke() is the one place left where $options['tools'] holds real, resolved
 * Tool instances on every round: decorating it is what lets ToolGatingRoundProcessor,
 * SkillScopedToolRoundProcessor, SubagentToolFilterRoundProcessor and ContextBudgetRoundProcessor
 * keep doing, per round, exactly what they did as input processors under 0.12.
 *
 * Decorates every 'ai.platform' tagged service (the tag, not the configured names, so a platform
 * the bundle did not end up creating is simply absent) — Ada only ever configures
 * the generic bridge, so in practice this is every ai.platform.generic.<name> instance. Two guards
 * keep the chain from running where it must not:
 *  - $input must be a MessageBag: App\Ai\Tier\UtilityLlm is the only other direct
 *    PlatformInterface::invoke() caller, and it never carries a toolbox worth gating;
 *  - $options['tools'] must be a non-empty list of resolved Tool objects: absent, empty or still a
 *    flat name list means there is nothing here yet for a round processor to act on (or, for
 *    UtilityLlm again, no toolbox at all).
 */
#[AsTagDecorator('ai.platform', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class RoundAwarePlatform implements PlatformInterface
{
    /**
     * @param iterable<RoundProcessorInterface> $processors
     */
    public function __construct(
        #[AutowireDecorated]
        private PlatformInterface $inner,
        #[AutowireIterator('app.ai.round_processor')]
        private iterable $processors,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        if (!$input instanceof MessageBag || !$this->hasResolvedTools($options)) {
            return $this->inner->invoke($model, $input, $options);
        }

        $round = new Round(\is_string($model) ? $model : $model->getName(), $input, $options);

        foreach ($this->processors as $processor) {
            $processor->process($round);
        }

        return $this->inner->invoke($model, $input, $round->getOptions());
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->inner->getModelCatalog();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function hasResolvedTools(array $options): bool
    {
        if (!isset($options['tools']) || !\is_array($options['tools']) || [] === $options['tools']) {
            return false;
        }

        foreach ($options['tools'] as $tool) {
            if (!$tool instanceof Tool) {
                return false;
            }
        }

        return true;
    }
}
