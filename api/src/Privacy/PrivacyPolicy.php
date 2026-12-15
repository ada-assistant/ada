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

namespace App\Privacy;

use App\Ai\ConversationContext;
use App\Ai\Subagent\SubagentScope;
use App\Ai\Tier\ActiveTierResolver;
use App\Ai\Tier\ConfiguredTiers;
use App\Channel\ChannelSettingsProvider;
use App\Enum\PrivacyLevel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The single source of "which privacy level is currently in play" — both what a reader may see
 * and what a writer's own output should be classified as.
 *
 * effectiveLevel() answers "what tier is actually producing/consuming content right now": a
 * delegated sub-task's own tier when one is running, else the current conversation's tier, else
 * PUBLIC — no context means no trust. Two different callers read this the same way but for
 * opposite reasons: rendering memory
 * uses it to decide what may be shown (fail-closed = restrictive, PUBLIC hides everything
 * private); MemoryWriteTool uses it to stamp a freshly saved fact (fail-closed would want
 * PRIVATE there) — but MemoryWriteTool always runs behind ConversationContext::requireOwner(),
 * which throws before the context-less branch is ever reached, so the two never actually
 * disagree in practice.
 *
 * The utility model (titles, memory folds, extraction, consolidation) is deliberately NOT gated
 * by this policy. It is one admin-chosen, admin-trusted pipe for internal upkeep — self-hosted or
 * not — not a second access-control boundary layered on top of the per-message classification
 * above: requiring a private utility model before those tasks would work at all would make the
 * whole memory system unusable for an install that cannot afford to self-host one. utilityLevel()
 * and memoryLevel() exist only for *disclosure* (the /memory page states plainly which model handles those tasks
 * and at what level, so the user can judge for themselves) — never as a condition that skips or
 * degrades a task.
 */
final readonly class PrivacyPolicy
{
    private ActiveTierResolver $activeTier;
    private ConversationContext $conversationContext;

    public function __construct(
        ConversationContext $conversationContext,
        SubagentScope $subagentScope,
        ConfiguredTiers $configuredTiers,
        #[Autowire('%ada.utility_model_privacy%')]
        private string $utilityModelPrivacy = 'public',
        #[Autowire('%ada.memory_model_privacy%')]
        private ?string $memoryModelPrivacy = null,
        private ?ChannelSettingsProvider $channels = null,
    ) {
        $this->conversationContext = $conversationContext;
        $this->activeTier = new ActiveTierResolver($conversationContext, $subagentScope, $configuredTiers);
    }

    public function utilityLevel(): PrivacyLevel
    {
        return PrivacyLevel::fromConfig($this->utilityModelPrivacy);
    }

    /** the level of the model the memory pipeline runs on, the utility model's unless another is configured */
    public function memoryLevel(): PrivacyLevel
    {
        return PrivacyLevel::fromConfig($this->memoryModelPrivacy ?? $this->utilityModelPrivacy);
    }

    public function effectiveLevel(): PrivacyLevel
    {
        $active = $this->activeTier->resolve();

        // no context means no trust
        if (null === $active) {
            return PrivacyLevel::PUBLIC;
        }

        // a sub-task's report flows back into the conversation: it may read private content only if
        // both tiers may, or a private fact would end up in a public model's context
        $conversation = $this->activeTier->conversationTier() ?? $active;

        return PrivacyLevel::PRIVATE === $active->privacy && PrivacyLevel::PRIVATE === $conversation->privacy && PrivacyLevel::PRIVATE === $this->channelLevel()
            ? PrivacyLevel::PRIVATE
            : PrivacyLevel::PUBLIC;
    }

    /**
     * A conversation held in a messaging app sends every answer to that platform: it reads private
     * content only if the operator declared the platform private (a self-hosted one). A platform
     * that is no longer set up is trusted with nothing; a conversation held nowhere else is not concerned.
     */
    private function channelLevel(): PrivacyLevel
    {
        $channel = $this->conversationContext->get()?->getChannel();
        if (null === $channel) {
            return PrivacyLevel::PRIVATE;
        }

        return $this->channels?->for($channel)->privacy ?? PrivacyLevel::PUBLIC;
    }

    /**
     * @return list<PrivacyLevel>
     */
    public function readableLevels(): array
    {
        return $this->effectiveLevel()->readable();
    }
}
