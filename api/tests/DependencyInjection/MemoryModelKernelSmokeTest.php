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

use App\Ai\Streaming\EmptyAnswerRescuer;
use App\Ai\Tier\OneShotLlm;
use App\Memory\MemoryLlm;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * config.test.json puts the memory model on the "tiny" platform, which no agent tier references.
 * AdaMemoryModelPass references it all the same, and a dangling Reference only surfaces at
 * compile time — which the unit tests of the pass never reach.
 */
final class MemoryModelKernelSmokeTest extends KernelTestCase
{
    public function testTheMemoryPlatformIsDeclaredEvenThoughNoTierReferencesIt(): void
    {
        self::bootKernel();

        self::assertTrue(self::getContainer()->has('ai.platform.generic.tiny'));
    }

    public function testTheMemoryPipelineResolvesItsOwnLlmOnADeclaredPlatform(): void
    {
        self::bootKernel();

        // instantiating them is the assertion: the platform Reference has to resolve
        self::assertInstanceOf(OneShotLlm::class, self::getContainer()->get('app.memory_llm'));
        self::assertInstanceOf(MemoryLlm::class, self::getContainer()->get(MemoryLlm::class));
    }

    public function testTheRescuerFindsATierPlatformUnderTheKeyItLooksUp(): void
    {
        self::bootKernel();

        $rescuer = self::getContainer()->get(EmptyAnswerRescuer::class);
        $platforms = (new \ReflectionProperty($rescuer, 'platforms'))->getValue($rescuer);

        self::assertInstanceOf(ContainerInterface::class, $platforms);
        self::assertTrue($platforms->has('generic.mistral'));
    }
}
