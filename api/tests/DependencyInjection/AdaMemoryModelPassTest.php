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

use App\Ai\Tier\OneShotLlm;
use App\DependencyInjection\Compiler\AdaMemoryModelPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Unit tests for the wiring of the memory LLM's platform/model/options from the ada.memory_model
 * parameter.
 */
final class AdaMemoryModelPassTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $memoryModel
     */
    private function process(?array $memoryModel): Definition
    {
        $container = new ContainerBuilder();
        $container->setParameter('ada.memory_model', $memoryModel);
        $container->setDefinition('app.memory_llm', new Definition(OneShotLlm::class));

        (new AdaMemoryModelPass())->process($container);

        return $container->getDefinition('app.memory_llm');
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function modelRow(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'scaleway',
            'model' => 'glm-5.2',
            'options' => ['temperature' => 0.3],
            'reasoning' => null,
        ], $overrides);
    }

    public function testWiresThePlatformModelAndOptions(): void
    {
        $definition = $this->process($this->modelRow());

        // the generic platform is a named collection: ai.platform.generic.<name>
        self::assertEquals(new Reference('ai.platform.generic.scaleway'), $definition->getArgument('$platform'));
        self::assertSame('glm-5.2', $definition->getArgument('$model'));
        self::assertSame(['temperature' => 0.3], $definition->getArgument('$options'));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}
     */
    private function mode(array $options, bool $isInternal = false, bool $isDefault = false): array
    {
        return ['label' => 'Mode', 'description' => '', 'options' => $options, 'is_internal' => $isInternal, 'is_default' => $isDefault];
    }

    public function testForcesTheModeMarkedInternalWhateverTheUserPicks(): void
    {
        // memory calls run on a tiny token budget that a thinking trace would swallow
        $definition = $this->process($this->modelRow([
            'options' => ['temperature' => 0.3, 'reasoning_effort' => 'high'],
            'reasoning' => [
                'deep' => $this->mode(['reasoning_effort' => 'high']),
                'off' => $this->mode(['reasoning_effort' => 'none'], true),
            ],
        ]));

        self::assertSame(['temperature' => 0.3, 'reasoning_effort' => 'none'], $definition->getArgument('$options'));
    }

    public function testFallsBackToTheDefaultModeWhenNoneIsMarkedInternal(): void
    {
        // AdaConfig always flags one, so this only guards a hand-built/stale parameter
        $definition = $this->process($this->modelRow([
            'options' => [],
            'reasoning' => [
                'deep' => $this->mode(['reasoning_effort' => 'high']),
                'off' => $this->mode(['reasoning_effort' => 'none']),
            ],
        ]));

        self::assertSame(['reasoning_effort' => 'high'], $definition->getArgument('$options'));
    }

    public function testFallsBackToTheFlaggedDefaultModeNotTheFirstOne(): void
    {
        $definition = $this->process($this->modelRow([
            'options' => [],
            'reasoning' => [
                'off' => $this->mode(['reasoning_effort' => 'none']),
                'balanced' => $this->mode(['reasoning_effort' => 'medium'], false, true),
                'deep' => $this->mode(['reasoning_effort' => 'high']),
            ],
        ]));

        self::assertSame(['reasoning_effort' => 'medium'], $definition->getArgument('$options'));
    }

    public function testLeavesTheDefinitionUntouchedWhenNoModelIsConfigured(): void
    {
        // the memory LLM throws at runtime instead, so the build itself must not fail
        $definition = $this->process(null);

        self::assertSame([], $definition->getArguments());
    }

    public function testAMissingMemoryParameterLeavesTheMemoryServiceAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('app.memory_llm', new Definition(OneShotLlm::class));

        (new AdaMemoryModelPass())->process($container);

        self::assertSame([], $container->getDefinition('app.memory_llm')->getArguments());
    }
}
