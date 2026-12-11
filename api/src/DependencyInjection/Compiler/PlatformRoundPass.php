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

namespace App\DependencyInjection\Compiler;

use App\Ai\Round\RoundAwarePlatform;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps every platform ai-bundle declares in RoundAwarePlatform — see its docblock for why. Reads
 * the 'ai.platform' tag rather than the configured platform names (App\DependencyInjection\AdaExtension)
 * so a platform the bundle did not end up creating is simply absent, the same reasoning
 * ExplainingToolboxPass applies to 'ai.toolbox'.
 *
 * The bundle itself never decorates 'ai.platform.generic.<name>' (verified against its
 * loadExtension() — it only ever declares it once), so there is no decoration-priority tug of war
 * to resolve here, unlike ExplainingToolboxPass/McpToolboxPass on 'ai.toolbox.<tier>'.
 */
final class PlatformRoundPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('ai.platform')) as $platformId) {
            $container->setDefinition(
                'app.ai.round_aware_platform.'.$platformId,
                (new Definition(RoundAwarePlatform::class))
                    ->setArguments([
                        new Reference('.inner'),
                        new TaggedIteratorArgument('app.ai.round_processor'),
                    ])
                    ->setDecoratedService($platformId),
            );
        }
    }
}
