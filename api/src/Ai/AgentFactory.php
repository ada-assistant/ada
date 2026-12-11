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
use Psr\Container\ContainerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

class AgentFactory
{
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private readonly ContainerInterface $agents,
    ) {
    }

    public function agentFor(Tier $tier): AgentInterface
    {
        if (!$this->agents->has($tier->name)) {
            throw new \RuntimeException(\sprintf('The "%s" agent tier is not wired into the container. The config.json "agents" section may have changed since the last build; run "bin/console cache:clear".', $tier->name));
        }

        return $this->agents->get($tier->name);
    }
}
