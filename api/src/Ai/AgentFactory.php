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

use App\Ai\Tier\Tier;
use Symfony\AI\Agent\AgentInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class AgentFactory
{
    public const string AGENT = 'ada';

    public function __construct(
        #[Autowire(service: 'ai.agent.'.self::AGENT)]
        private readonly AgentInterface $agent,
    ) {
    }

    public function agentFor(Tier $tier): AgentInterface
    {
        return new TierAgent($this->agent, $tier);
    }
}
