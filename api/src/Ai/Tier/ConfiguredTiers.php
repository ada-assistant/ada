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
use App\Entity\Conversation;
use App\Enum\PrivacyLevel;
use App\Enum\TierSurface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The agent tiers configured in config.json (%ada.chat_tiers%), in declaration order.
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
    public function __construct(
        #[Autowire('%ada.chat_tiers%')]
        array $chatTiers,
    ) {
        $tiers = [];
        foreach ($chatTiers as $name => $row) {
            $tiers[$name] = new Tier(
                name: $name,
                label: $row['label'],
                description: $row['description'],
                platform: $row['platform'],
                model: $row['model'],
                options: $row['options'],
                quotaMultiplier: $row['quota_multiplier'],
                isDefault: $row['is_default'],
                // ?? null tolerates a container compiled before the key existed (a deploy always
                // runs cache:clear, but a stale parameter must degrade, not fatal)
                reasoning: null !== ($reasoning = $row['reasoning'] ?? null) ? new ReasoningModes($reasoning) : null,
                // same tolerance for a container compiled before this key existed — falls back to
                // the enum's own fail-closed default (PUBLIC) rather than trusting a stale row
                // @phpstan-ignore nullCoalesce.offset (AdaConfig always sets it; the ?? is for a stale compiled parameter, which the static type cannot see)
                privacy: PrivacyLevel::fromConfig($row['privacy'] ?? null),
                // @phpstan-ignore nullCoalesce.offset (same stale-parameter tolerance as above; the permissive default is the historical behaviour, not a trust decision)
                inlineMemory: $row['inline_memory'] ?? true,
                // @phpstan-ignore nullCoalesce.offset (same stale-parameter tolerance; absent means no vision, the safe side)
                vision: $row['vision'] ?? false,
                contextBudgetTokens: $row['context_budget_tokens'] ?? null,
                // absent keys are the historical behaviour (also a stale compiled parameter)
                staticTools: $row['static_tools'] ?? false,
                compactPrompt: $row['compact_prompt'] ?? false,
                excludedTools: $row['exclude_tools'] ?? [],
                // absent is every surface (also a stale compiled parameter)
                surfaces: array_map(TierSurface::from(...), $row['surfaces'] ?? array_column(TierSurface::cases(), 'value')),
            );
        }

        $this->tiers = $tiers;
    }

    /**
     * @return list<Tier> in config.json declaration order (= UI order); all of them without a surface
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

        throw new \RuntimeException('Ada config: no agent tier is configured. Add at least one entry to "agents" in config.json, then run "bin/console cache:clear".');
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

        return $offered[0] ?? throw new \RuntimeException(\sprintf('Ada config: no agent tier is available on "%s". Add at least one entry to "agents" in config.json, then run "bin/console cache:clear".', $surface->value));
    }
}
