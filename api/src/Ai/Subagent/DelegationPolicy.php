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

use App\Ai\ConversationContext;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\Tier;
use App\Enum\PrivacyLevel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A scheduled turn is offered delegating only when its sub-task would run on another tier than its
 * own (the point is a cheaper tier doing the reading). A CLI conversation always is: there the gain is
 * the context, which a repository exploration would otherwise fill with tool output, not the price.
 * Both facts are fixed for a conversation, which keeps the tools[] block byte-identical from one turn
 * to the next.
 */
class DelegationPolicy
{
    public function __construct(
        private readonly ConversationContext $conversationContext,
        private readonly SubagentScope $scope,
        private readonly ConfiguredTiers $tiers,
        private readonly ActiveTierResolver $activeTier,
        private readonly LoggerInterface $logger,
        // empty runs sub-tasks on the default tier
        #[Autowire('%env(ada:ADA_SUBAGENT_TIER)%')]
        private readonly string $subagentTier = '',
    ) {
    }

    public function isAvailable(): bool
    {
        if ($this->scope->isActive()) {
            return false;
        }

        $conversation = $this->conversationContext->get();
        if (true === $conversation?->isCli()) {
            return true;
        }

        if (true !== $conversation?->isScheduled()) {
            return false;
        }

        return $this->resolve()['tier']->name !== $this->activeTier->conversationTier()?->name;
    }

    // a scheduled turn is steered to delegate its heavy reads; a CLI one delegates when it chooses to
    public function limitsDirectReads(): bool
    {
        return true === $this->conversationContext->get()?->isScheduled();
    }

    /**
     * The configured tier, unless it is public and this conversation's is private: the task prompt
     * is written from the conversation, so it must not reach a model the user did not trust with it.
     *
     * @return array{0: Tier, 1: string|null} the tier and a note for the model when it was not the configured one
     */
    public function subtaskTier(): array
    {
        $resolved = $this->resolve();

        if ($resolved['fellBack']) {
            $this->logger->info('A delegated sub-task stayed on the conversation tier: the configured one is less private.', [
                'model_tier' => $resolved['tier']->name,
                'configured_tier' => $this->tiers->resolveAny($this->subagentTier)->name,
            ]);

            return [$resolved['tier'], 'The sub-task ran on this conversation\'s own tier because the configured sub-task tier is not private enough for it.'];
        }

        return [$resolved['tier'], null];
    }

    /**
     * @return array{tier: Tier, fellBack: bool}
     */
    private function resolve(): array
    {
        $configured = $this->tiers->resolveAny($this->subagentTier);
        $conversationTier = $this->activeTier->conversationTier() ?? $configured;

        if (PrivacyLevel::PRIVATE === $conversationTier->privacy && PrivacyLevel::PRIVATE !== $configured->privacy) {
            return ['tier' => $conversationTier, 'fellBack' => true];
        }

        return ['tier' => $configured, 'fellBack' => false];
    }
}
