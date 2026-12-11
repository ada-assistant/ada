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

namespace App\Tests\Double;

use App\Ai\AgentFactory;
use App\Ai\Tier\Tier;
use Symfony\AI\Agent\AgentInterface;

/**
 * Returns one given agent whatever the tier — see FakeAgentFactory for why the parent
 * constructor is deliberately not called.
 */
final class StubAgentFactory extends AgentFactory
{
    public function __construct(private readonly AgentInterface $agent)
    {
    }

    public function agentFor(Tier $tier): AgentInterface
    {
        return $this->agent;
    }
}
