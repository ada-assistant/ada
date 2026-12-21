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
use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Tier\ConfiguredTiers;
use App\Ai\Tier\OneShotLlm;
use App\Memory\MemoryLlm;
use Symfony\AI\Agent\AgentInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the real container builds from the stored configuration (config.test.json while nothing was
 * saved): the memory model sits on the "tiny" provider, which no agent tier references.
 */
final class MemoryModelKernelSmokeTest extends KernelTestCase
{
    public function testEveryConfiguredProviderIsBuiltOnDemand(): void
    {
        self::bootKernel();
        $platforms = self::getContainer()->get(ConfiguredPlatforms::class);

        self::assertTrue($platforms->has('tiny'));
        self::assertTrue($platforms->has('mistral'));
        self::assertFalse($platforms->has('nope'));
        self::assertSame($platforms->get('tiny'), $platforms->get('tiny'));
    }

    public function testTheMemoryPipelineResolvesItsOwnLlm(): void
    {
        self::bootKernel();

        // instantiating them is the assertion: the factory has to find the model and its provider
        self::assertInstanceOf(OneShotLlm::class, self::getContainer()->get('app.memory_llm'));
        self::assertInstanceOf(MemoryLlm::class, self::getContainer()->get(MemoryLlm::class));
    }

    public function testTheContainerKnowsOneAgentAndTheTiersOfTheConfiguration(): void
    {
        self::bootKernel();

        self::assertInstanceOf(AgentInterface::class, self::getContainer()->get('ai.agent.'.AgentFactory::AGENT));
        self::assertSame(['fast', 'medium', 'private'], array_map(static fn ($tier): string => $tier->name, self::getContainer()->get(ConfiguredTiers::class)->all()));
    }
}
