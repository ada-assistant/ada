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

namespace App\Quota;

use App\Config\InstanceConfigStore;
use App\Enum\UsageSource;

/**
 * The estimated cost of a call, at the price of the moment: a later change of price rewrites nothing.
 */
class ModelPricing
{
    public function __construct(
        private readonly InstanceConfigStore $config,
    ) {
    }

    // millionths of the currency, null for a model without a price
    public function cost(UsageEntry $entry): ?int
    {
        $price = $this->config->current()->modelPrices()[$entry->model] ?? null;
        if (null === $price) {
            return null;
        }

        if (UsageSource::MEDIA === $entry->source) {
            return isset($price['unit']) ? (int) round($price['unit'] * 1_000_000) : null;
        }

        if (!isset($price['input'], $price['output'])) {
            return null;
        }

        $cached = min($entry->cachedInputTokens, $entry->inputTokens);

        // a price per million tokens times a number of tokens is already in millionths
        return (int) round(
            ($entry->inputTokens - $cached) * $price['input']
            + $cached * ($price['cached_input'] ?? $price['input'])
            + $entry->outputTokens * $price['output'],
        );
    }
}
