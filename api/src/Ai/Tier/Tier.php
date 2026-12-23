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

use App\Enum\PrivacyLevel;
use App\Enum\TierSurface;

/**
 * One configured agent tier (the configuration "agents.<name>"). Built only by ConfiguredTiers
 * from %ada.chat_tiers%.
 */
final readonly class Tier
{
    /**
     * @param array<string, mixed> $options   per-model call options sent verbatim in the request body
     * @param ReasoningModes|null  $reasoning null when the model declares no reasoning modes, which
     *                                        is also what hides the user-facing picker
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public string $platform,
        public string $model,
        public array $options,
        public float $quotaMultiplier,
        public bool $isDefault,
        public ?ReasoningModes $reasoning = null,
        // defaults fail-closed: a Tier built without specifying it (a stray test double) takes
        // the restrictive path rather than the permissive one
        public PrivacyLevel $privacy = PrivacyLevel::PUBLIC,
        // true is the historical behaviour; false is an opt-in for a backend whose prompt cache
        // cannot afford the `# Memory` section changing (see UserMemoryProvider::load())
        public bool $inlineMemory = true,
        // false until the model is declared to read images: sending one to a model that cannot
        // fails the whole request, so the permissive default would be the dangerous one
        public bool $vision = false,
        // null falls back to advanced.context_budget_tokens, 0 turns the guard off for this model
        public ?int $contextBudgetTokens = null,
        // true sends every tool from the first round (see SkillScopedToolRoundProcessor); false is
        // the progressive disclosure, where a skill's schemas appear once it has been read
        public bool $staticTools = false,
        // a shorter system prompt, for a model whose time to first token is its prompt's size
        public bool $compactPrompt = false,
        /** @var list<string> tools never offered to this model */
        public array $excludedTools = [],
        /** @var list<TierSurface> where the tier is offered */
        public array $surfaces = [TierSurface::WEB, TierSurface::CLI],
        // the key of its "models" entry, which carries its price
        public string $modelRef = '',
    ) {
    }

    /**
     * What a call on this tier sends: the caller's own defaults, the model's options over them, then the
     * reasoning mode's on top, so a knob the model still carries in its "options" never fights the mode.
     *
     * @param array<string, mixed> $defaults
     * @param string|null          $mode     the one the user picked; unknown or null is the default one
     *
     * @return array<string, mixed>
     */
    public function callOptions(array $defaults = [], ?string $mode = null): array
    {
        return [...$defaults, ...$this->options, ...($this->reasoning?->resolve($mode)->options ?? [])];
    }

    /**
     * The same for a task nobody watches (title, draft, sub-task): it runs on the mode marked "internal",
     * whatever the conversation picked.
     *
     * @param array<string, mixed> $defaults
     *
     * @return array<string, mixed>
     */
    public function internalCallOptions(array $defaults = []): array
    {
        return [...$defaults, ...$this->options, ...($this->reasoning?->internal()->options ?? [])];
    }

    public function availableOn(TierSurface $surface): bool
    {
        return \in_array($surface, $this->surfaces, true);
    }
}
