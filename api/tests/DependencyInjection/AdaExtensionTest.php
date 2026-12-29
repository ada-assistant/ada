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

namespace App\Tests\DependencyInjection;

use App\Ai\AgentFactory;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Toolbox\DelegationInterleavingExecutor;
use App\DependencyInjection\AdaExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * AdaExtension compiles nothing of the instance's configuration: one agent, whatever the tiers are.
 */
final class AdaExtensionTest extends TestCase
{
    public function testPrependDeclaresOneAgentOnTheRoutingPlatform(): void
    {
        $container = new ContainerBuilder();
        (new AdaExtension())->prepend($container);

        $agents = $container->getExtensionConfig('ai')[0]['agent'];

        self::assertSame([AgentFactory::AGENT], array_keys($agents));
        $agent = $agents[AgentFactory::AGENT];
        self::assertSame(RoutingPlatform::class, $agent['platform']);
        // every tagged tool, run one after the other except several delegations of one round
        self::assertSame(['enabled' => true, 'execution_strategy' => DelegationInterleavingExecutor::class], $agent['tools']);
        self::assertTrue($agent['include_sources']);
        self::assertFalse($agent['fault_tolerant_toolbox']);
        // the tier's own prompt is written by TierSystemPromptInputProcessor, and no vendor memory processor
        self::assertArrayNotHasKey('prompt', $agent);
        self::assertArrayNotHasKey('memory', $agent);
        // read when the agent is built, never baked in; one round more than the limit, the one where
        // FinalRoundRoundProcessor takes the tools from a model that ignored its last request
        self::assertSame('%env(increment:ada:ADA_RUNNER_MAX_TOOL_CALLS)%', $agent['max_tool_calls']);
        // no provider is declared: a key never reaches the compiled container
        self::assertArrayNotHasKey('platform', $container->getExtensionConfig('ai')[0]);
    }

    public function testSharedPathsResolveOnTheRepositoryRoot(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('ada.root_dir', '/srv/app');
        (new AdaExtension())->load([], $container);

        self::assertSame('/srv/app/skills', $container->getParameter('ada.bundled_skills_path'));
    }
}
