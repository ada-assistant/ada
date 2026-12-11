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

use App\Ai\Round\RoundAwarePlatform;
use App\Ai\Toolbox\ExplainingToolbox;
use App\Ai\Toolbox\McpToolbox;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Platform\Platform;
use Symfony\Component\DependencyInjection\Compiler\AutowireAsDecoratorPass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\TagDecoratorPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The order that matters — ExplainingToolbox outermost, so it explains an MCP tool's failure to the
 * model and caps its result — is one attribute argument on McpToolbox: invisible in a diff and easy
 * to drop.
 */
final class TagDecoratorsTest extends TestCase
{
    public function testExplainingToolboxWrapsMcpToolboxWhichWrapsTheRawToolbox(): void
    {
        $container = $this->container([ExplainingToolbox::class, McpToolbox::class]);
        $container->setDefinition('ai.toolbox.fast', (new Definition(Toolbox::class))->addTag('ai.toolbox', ['name' => 'fast']));
        $container->setDefinition('ai.toolbox.expert', (new Definition(Toolbox::class))->addTag('ai.toolbox', ['name' => 'expert']));

        $this->decorate($container);

        foreach (['ai.toolbox.fast', 'ai.toolbox.expert'] as $id) {
            self::assertSame([ExplainingToolbox::class, McpToolbox::class, Toolbox::class], $this->chain($container, $id));
        }
    }

    public function testTheOrderDoesNotDependOnWhichDecoratorIsDeclaredFirst(): void
    {
        $container = $this->container([McpToolbox::class, ExplainingToolbox::class]);
        $container->setDefinition('ai.toolbox.fast', (new Definition(Toolbox::class))->addTag('ai.toolbox', ['name' => 'fast']));

        $this->decorate($container);

        self::assertSame([ExplainingToolbox::class, McpToolbox::class, Toolbox::class], $this->chain($container, 'ai.toolbox.fast'));
    }

    public function testEveryTaggedPlatformIsDecoratedWithRoundAwarePlatform(): void
    {
        $container = $this->container([RoundAwarePlatform::class]);
        $container->setDefinition('ai.platform.generic.scaleway', (new Definition(Platform::class))->addTag('ai.platform', ['name' => 'generic.scaleway']));
        $container->setDefinition('ai.platform.generic.untagged', new Definition(Platform::class));

        $this->decorate($container);

        self::assertSame([RoundAwarePlatform::class, Platform::class], $this->chain($container, 'ai.platform.generic.scaleway'));
        self::assertSame([Platform::class], $this->chain($container, 'ai.platform.generic.untagged'));
    }

    public function testAContainerWithoutAnyToolboxOrPlatformStillCompiles(): void
    {
        $container = $this->container([ExplainingToolbox::class, McpToolbox::class, RoundAwarePlatform::class]);

        $this->decorate($container);

        self::assertFalse($container->hasDefinition(ExplainingToolbox::class));
        self::assertFalse($container->hasDefinition(McpToolbox::class));
        self::assertFalse($container->hasDefinition(RoundAwarePlatform::class));
    }

    /** @param list<class-string> $decorators */
    private function container(array $decorators): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach ($decorators as $class) {
            $container->setDefinition($class, (new Definition($class))->setAutowired(true));
        }

        return $container;
    }

    private function decorate(ContainerBuilder $container): void
    {
        new AutowireAsDecoratorPass()->process($container);
        new TagDecoratorPass()->process($container);
        new DecoratorServicePass()->process($container);
    }

    /** @return list<string|null> the classes from the outermost service down to the decorated one */
    private function chain(ContainerBuilder $container, string $id): array
    {
        $chain = [];
        do {
            $definition = $container->findDefinition($id);
            $chain[] = $definition->getClass();
        } while (null !== $id = $definition->innerServiceId);

        return $chain;
    }
}
