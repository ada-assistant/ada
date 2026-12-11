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

namespace App\Tests\DependencyInjection\Compiler;

use App\Ai\Round\RoundAwarePlatform;
use App\DependencyInjection\Compiler\PlatformRoundPass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Platform;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Unlike ExplainingToolboxPass/McpToolboxPass on 'ai.toolbox.<tier>', there is only one decorator
 * on 'ai.platform.<name>' — no ordering to negotiate with another pass, since ai-bundle never
 * decorates the generic platform itself (see PlatformRoundPass's own docblock).
 */
final class PlatformRoundPassTest extends TestCase
{
    public function testEveryTaggedPlatformIsDecoratedWithRoundAwarePlatform(): void
    {
        $container = new ContainerBuilder();

        $platform = new Definition(Platform::class);
        $platform->addTag('ai.platform', ['name' => 'generic.scaleway']);
        $container->setDefinition('ai.platform.generic.scaleway', $platform);

        new PlatformRoundPass()->process($container);
        new DecoratorServicePass()->process($container);

        $outer = $container->getDefinition((string) $container->getAlias('ai.platform.generic.scaleway'));
        self::assertSame(RoundAwarePlatform::class, $outer->getClass());

        $inner = $container->findDefinition((string) $outer->getArgument(0));
        self::assertSame(Platform::class, $inner->getClass());
    }

    public function testAPlatformNeverTaggedIsLeftUndecorated(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('ai.platform.generic.untagged', new Definition(Platform::class));

        new PlatformRoundPass()->process($container);

        self::assertFalse($container->hasAlias('ai.platform.generic.untagged'));
        self::assertSame(Platform::class, $container->getDefinition('ai.platform.generic.untagged')->getClass());
    }
}
