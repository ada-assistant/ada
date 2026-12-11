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
 * Test double for AgentFactory.
 *
 * Bypasses all real platform calls and processor chains, returning a FakeAgent
 * regardless of the requested tier. Wired in config/services.yaml (when@test) so
 * that any code path invoking the agent (e.g. ConversationRunner via sync://) gets
 * a fully deterministic response without credentials or network access.
 *
 * @see FakeAgent
 */
final class FakeAgentFactory extends AgentFactory
{
    /**
     * Do NOT call parent::__construct — all constructor arguments would need to be
     * satisfied (the ai.agent service locator) but none of them are needed here.
     * Symfony DI resolves arguments only for the declared class; this no-arg
     * constructor is intentional.
     */
    public function __construct()
    {
    }

    public function agentFor(Tier $tier): AgentInterface
    {
        return new FakeAgent();
    }
}
