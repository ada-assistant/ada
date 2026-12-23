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

use App\Config\AdaConfig;
use App\Config\InstanceConfigStore;
use App\Entity\Conversation;
use App\Enum\PrivacyLevel;
use App\Enum\TierSurface;

/**
 * The agent tiers of the configuration, in declaration order: read once when a process first needs them.
 *
 * @phpstan-import-type AgentTier from AdaConfig
 */
final readonly class ConfiguredTiers
{
    /** @var array<string, Tier> */
    private array $tiers;

    /**
     * @param array<string, AgentTier> $chatTiers
     */
    public function __construct(array $chatTiers)
    {
        $tiers = [];
        foreach ($chatTiers as $name => $row) {
            $tiers[$name] = new Tier(
                name: $name,
                label: $row['label'],
                description: $row['description'],
                platform: $row['platform'],
                model: $row['model'],
                modelRef: $row['model_ref'] ?? '',
                options: $row['options'],
                quotaMultiplier: $row['quota_multiplier'],
                isDefault: $row['is_default'],
                reasoning: null !== ($reasoning = $row['reasoning'] ?? null) ? new ReasoningModes($reasoning) : null,
                // @phpstan-ignore nullCoalesce.offset (AdaConfig always sets it; the ?? is for a row built by hand, which falls back to the enum's fail-closed default)
                privacy: PrivacyLevel::fromConfig($row['privacy'] ?? null),
                // @phpstan-ignore nullCoalesce.offset (a row built by hand; the permissive default is the historical behaviour, not a trust decision)
                inlineMemory: $row['inline_memory'] ?? true,
                // @phpstan-ignore nullCoalesce.offset (a row built by hand; absent means no vision, the safe side)
                vision: $row['vision'] ?? false,
                contextBudgetTokens: $row['context_budget_tokens'] ?? null,
                // absent keys are the historical behaviour
                staticTools: $row['static_tools'] ?? false,
                compactPrompt: $row['compact_prompt'] ?? false,
                excludedTools: $row['exclude_tools'] ?? [],
                // absent is every surface
                surfaces: array_map(TierSurface::from(...), $row['surfaces'] ?? array_column(TierSurface::cases(), 'value')),
            );
        }

        $this->tiers = $tiers;
    }

    public static function fromStore(InstanceConfigStore $store): self
    {
        return new self($store->current()->agentTiers());
    }

    /**
     * @return list<Tier> in declaration order (= UI order); all of them without a surface
     */
    public function all(?TierSurface $surface = null): array
    {
        return array_values(null === $surface ? $this->tiers : array_filter($this->tiers, static fn (Tier $tier): bool => $tier->availableOn($surface)));
    }

    // without a surface, any configured tier (a sub-task's tier is the operator's, not a surface's)
    public function get(string $name, ?TierSurface $surface = null): ?Tier
    {
        $tier = $this->tiers[$name] ?? null;

        return null === $tier || (null !== $surface && !$tier->availableOn($surface)) ? null : $tier;
    }

    // the single clamp for a stored tier name: null, '', a tier removed since or one this surface does not offer falls back to its default
    public function resolve(?string $name, TierSurface $surface): Tier
    {
        return (null !== $name && '' !== $name ? $this->get($name, $surface) : null) ?? $this->default($surface);
    }

    // for what belongs to no surface (a sub-task, the debug commands): any tier, else the flagged default
    public function resolveAny(?string $name): Tier
    {
        if (null !== $name && null !== $tier = $this->get($name)) {
            return $tier;
        }

        foreach ($this->tiers as $tier) {
            if ($tier->isDefault) {
                return $tier;
            }
        }

        throw new NoTierConfiguredException('Ada config: no agent tier is configured. Add one in the administration, under Tiers.');
    }

    public function resolveFor(Conversation $conversation): Tier
    {
        return $this->resolve($conversation->getModel(), TierSurface::of($conversation));
    }

    // the flagged tier when the surface offers it, else the first one it does
    public function default(TierSurface $surface): Tier
    {
        $offered = $this->all($surface);
        foreach ($offered as $tier) {
            if ($tier->isDefault) {
                return $tier;
            }
        }

        return $offered[0] ?? throw new NoTierConfiguredException(\sprintf('Ada config: no agent tier is available on "%s". Add one in the administration, under Tiers.', $surface->value));
    }
}
