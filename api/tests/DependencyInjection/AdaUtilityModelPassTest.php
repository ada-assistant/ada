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

use App\Ai\Tier\UtilityLlm;
use App\DependencyInjection\Compiler\AdaUtilityModelPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Unit tests for the wiring of UtilityLlm's platform/model/options from the ada.utility_model
 * parameter.
 */
final class AdaUtilityModelPassTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $utilityModel
     */
    private function process(?array $utilityModel): Definition
    {
        $container = new ContainerBuilder();
        $container->setParameter('ada.utility_model', $utilityModel);
        $container->setDefinition(UtilityLlm::class, new Definition(UtilityLlm::class));

        (new AdaUtilityModelPass())->process($container);

        return $container->getDefinition(UtilityLlm::class);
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
            'is_utility' => true,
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
        // titles and memory folds run on a tiny token budget that a thinking trace would swallow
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
        // UtilityLlm throws at runtime instead, so the build itself must not fail
        $definition = $this->process(null);

        self::assertSame([], $definition->getArguments());
    }

    public function testTheMemoryPipelineGetsItsOwnModelAndTheUtilityOneIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('ada.utility_model', $this->modelRow());
        $container->setParameter('ada.memory_model', $this->modelRow(['platform' => 'big', 'model' => 'qwen3-30b', 'options' => []]));
        $container->setDefinition(UtilityLlm::class, new Definition(UtilityLlm::class));
        $container->setDefinition('app.memory_llm', new Definition(UtilityLlm::class));

        (new AdaUtilityModelPass())->process($container);

        self::assertSame('glm-5.2', $container->getDefinition(UtilityLlm::class)->getArgument('$model'));
        self::assertSame('qwen3-30b', $container->getDefinition('app.memory_llm')->getArgument('$model'));
        self::assertEquals(new Reference('ai.platform.generic.big'), $container->getDefinition('app.memory_llm')->getArgument('$platform'));
    }

    public function testAMissingMemoryParameterLeavesTheMemoryServiceAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('ada.utility_model', $this->modelRow());
        $container->setDefinition(UtilityLlm::class, new Definition(UtilityLlm::class));
        $container->setDefinition('app.memory_llm', new Definition(UtilityLlm::class));

        (new AdaUtilityModelPass())->process($container);

        self::assertSame([], $container->getDefinition('app.memory_llm')->getArguments());
    }
}
