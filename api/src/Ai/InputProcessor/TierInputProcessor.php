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

namespace App\Ai\InputProcessor;

use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\ConfiguredTiers;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

/**
 * First of all: the compiled agent has no model of its own, the tier of the call names it.
 */
#[AsInputProcessor(priority: 1000)]
final readonly class TierInputProcessor implements InputProcessorInterface
{
    public function __construct(private ConfiguredTiers $tiers)
    {
    }

    public function processInput(Input $input): void
    {
        $name = $input->getOptions()[RoutingPlatform::TIER_OPTION] ?? null;
        $tier = \is_string($name) ? $this->tiers->get($name) : null;
        if (null === $tier) {
            throw new \RuntimeException('The agent was called without a configured tier: go through App\\Ai\\AgentFactory.');
        }

        $input->setModel($tier->model);
    }
}
