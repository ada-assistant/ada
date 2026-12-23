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

use App\Ai\Platform\ConfiguredPlatforms;
use App\Quota\UtilityMeter;
use Psr\Log\LoggerInterface;

/**
 * OneShotLlm's one-shot call, on a chosen tier: for the internal tasks that read what only that tier
 * may see (a conversation's title, a conversation drafted into a task). No tools,
 * no system prompt of the chat, the tier's internal reasoning mode. The caller meters it when it is billable.
 */
readonly class TierLlm
{
    public function __construct(
        private ConfiguredPlatforms $platforms,
        private ?LoggerInterface $logger = null,
        private ?UtilityMeter $meter = null,
    ) {
    }

    // '' when the model returned nothing usable, like OneShotLlm; $unbilled counts the call for the instance,
    // and a caller that meters its owner leaves it off
    public function invoke(Tier $tier, string $prompt, ?int $maxTokens = null, ?string $system = null, bool $unbilled = false): string
    {
        if (!$this->platforms->has($tier->platform)) {
            throw new \RuntimeException(\sprintf('No platform "%s" is configured for the tier "%s".', $tier->platform, $tier->name));
        }

        $options = array_merge($tier->options, $tier->reasoning?->internal()->options ?? []);

        $meter = $unbilled ? $this->meter?->of($tier->modelRef, $tier->name) : null;

        return (new OneShotLlm($this->platforms->get($tier->platform), $tier->model, $options, $this->logger, $meter))->invoke($prompt, $maxTokens, $system);
    }
}
