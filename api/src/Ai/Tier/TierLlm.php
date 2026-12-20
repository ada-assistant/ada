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

use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * OneShotLlm's one-shot call, on a chosen tier: for the internal tasks that read what only that tier
 * may see (a conversation's title, a conversation drafted into a task). No tools,
 * no system prompt of the chat, the tier's internal reasoning mode. The caller meters it when it is billable.
 *
 * The platforms are the generic ones the container already declares, one per configured provider
 * (see AdaTierPlatformPass).
 */
readonly class TierLlm
{
    /**
     * @param ServiceLocator<PlatformInterface> $platforms
     */
    public function __construct(
        private ServiceLocator $platforms,
        private ?LoggerInterface $logger = null,
    ) {
    }

    // '' when the model returned nothing usable, like OneShotLlm
    public function invoke(Tier $tier, string $prompt, ?int $maxTokens = null, ?string $system = null): string
    {
        if (!$this->platforms->has($tier->platform)) {
            throw new \RuntimeException(\sprintf('No platform "%s" is configured for the tier "%s".', $tier->platform, $tier->name));
        }

        $options = array_merge($tier->options, $tier->reasoning?->internal()->options ?? []);

        return (new OneShotLlm($this->platforms->get($tier->platform), $tier->model, $options, $this->logger))->invoke($prompt, $maxTokens, $system);
    }
}
