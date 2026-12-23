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

namespace App\Ai;

use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\Tier;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * The compiled agent, called for one tier: the tier rides in the call options, where
 * TierInputProcessor (model), TierSystemPromptInputProcessor (prompt) and RoutingPlatform (provider) read it.
 */
final readonly class TierAgent implements AgentInterface
{
    public function __construct(
        private AgentInterface $agent,
        private Tier $tier,
    ) {
    }

    public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
    {
        return $this->agent->call($input, [RoutingPlatform::TIER_OPTION => $this->tier->name] + $options);
    }

    public function getName(): string
    {
        return $this->tier->name;
    }
}
