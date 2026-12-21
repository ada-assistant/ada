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

namespace App\Tests\Ai;

use App\Ai\AgentFactory;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\Tier;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;

final class AgentFactoryTest extends TestCase
{
    public function testTheOneAgentIsCalledWithTheTierInItsOptions(): void
    {
        $agent = new class implements AgentInterface {
            /** @var array<string, mixed> */
            public array $options = [];

            public function call(mixed $input, array $options = []): Execution
            {
                $this->options = $options;

                return new Execution(static fn (): \Generator => yield from []);
            }

            public function getName(): string
            {
                return 'ada';
            }
        };
        $tier = new Tier(name: 'raisonnement', label: 'Raisonnement', description: '', platform: 'p', model: 'm', options: [], quotaMultiplier: 1.0, isDefault: true);

        $tierAgent = (new AgentFactory($agent))->agentFor($tier);
        $tierAgent->call('Hello', ['max_tokens' => 10, RoutingPlatform::TIER_OPTION => 'forged']);

        self::assertSame('raisonnement', $tierAgent->getName());
        // the tier of the factory wins over whatever the caller passed
        self::assertSame([RoutingPlatform::TIER_OPTION => 'raisonnement', 'max_tokens' => 10], $agent->options);
    }
}
