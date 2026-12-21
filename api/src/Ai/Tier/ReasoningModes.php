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

/**
 * The reasoning modes a model declares, in the configuration's declaration order (= UI order).
 *
 * Never empty: AdaConfig rejects an empty declaration, and a model that declares nothing has no
 * ReasoningModes at all (Tier::$reasoning is null).
 *
 * @phpstan-import-type ReasoningConfig from AdaConfig
 */
final readonly class ReasoningModes
{
    /** @var array<string, ReasoningMode> */
    private array $modes;

    /**
     * @param ReasoningConfig $rows
     */
    public function __construct(array $rows)
    {
        $modes = [];
        foreach ($rows as $name => $row) {
            $modes[$name] = new ReasoningMode(
                name: $name,
                label: $row['label'],
                description: $row['description'],
                options: $row['options'],
                isInternal: $row['is_internal'],
                isDefault: $row['is_default'],
            );
        }

        $this->modes = $modes;
    }

    /**
     * @return list<ReasoningMode> in the configuration's declaration order (= UI order)
     */
    public function all(): array
    {
        return array_values($this->modes);
    }

    public function get(string $name): ?ReasoningMode
    {
        return $this->modes[$name] ?? null;
    }

    // the single clamp for a stored mode name: null, '' or a mode removed since fall back to the default
    public function resolve(?string $name): ReasoningMode
    {
        return (null !== $name && '' !== $name ? $this->modes[$name] ?? null : null) ?? $this->default();
    }

    /** the mode flagged "default": true, else the first declared one */
    public function default(): ReasoningMode
    {
        foreach ($this->modes as $mode) {
            if ($mode->isDefault) {
                return $mode;
            }
        }

        return $this->all()[0] ?? throw new \LogicException('A reasoning declaration always carries at least one mode.');
    }

    /**
     * The mode marked "internal": true, or the default one. What every short, budgeted task runs
     * on whatever the user picked — conversation titles and memory folds (through
     * TierLlm and AdaMemoryModelPass → OneShotLlm).
     */
    public function internal(): ReasoningMode
    {
        foreach ($this->modes as $mode) {
            if ($mode->isInternal) {
                return $mode;
            }
        }

        // AdaConfig always flags exactly one mode; this only covers a container compiled before
        // the flag existed, same tolerance as ConfiguredTiers' own "?? null" on the reasoning key
        return $this->default();
    }

    /** false for a single declared mode: it always applies, there is nothing to pick */
    public function isSelectable(): bool
    {
        return \count($this->modes) > 1;
    }
}
