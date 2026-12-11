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

namespace App\Ai\Tier;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;

/**
 * Which tier is producing or consuming content *right now*: a delegated sub-task's own tier while
 * one runs (it may differ from the parent conversation's), else the current conversation's tier,
 * else none. App\Privacy\PrivacyPolicy and App\Memory\UserMemoryProvider both key decisions off
 * this exact rule; two independent copies of it would drift.
 */
final readonly class ActiveTierResolver
{
    public function __construct(
        private ConversationContext $conversationContext,
        private SubagentScope $subagentScope,
        private ConfiguredTiers $configuredTiers,
    ) {
    }

    public function resolve(): ?Tier
    {
        if ($this->subagentScope->isActive() && null !== $tier = $this->subagentScope->activeTier()) {
            return $tier;
        }

        return $this->conversationTier();
    }

    // the tier of the conversation itself, whatever sub-task is running: the one a report flows back to
    public function conversationTier(): ?Tier
    {
        $conversation = $this->conversationContext->get();

        return null !== $conversation ? $this->configuredTiers->resolve($conversation->getModel()) : null;
    }
}
