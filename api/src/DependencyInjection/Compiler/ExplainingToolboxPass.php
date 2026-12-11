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

use App\Ai\Toolbox\ExplainingToolbox;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps every agent toolbox in ExplainingToolbox, taking over the fault tolerance the vendor
 * FaultTolerantToolbox provides (disabled in AdaExtension::agentConfig()).
 *
 * Reads the ai.toolbox tags rather than the configured tier names so a toolbox the bundle did
 * not create (tools disabled on an agent) is simply absent.
 */
final class ExplainingToolboxPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('ai.toolbox')) as $toolboxId) {
            $container->setDefinition(
                'app.ai.explaining_toolbox.'.$toolboxId,
                (new Definition(ExplainingToolbox::class))
                    ->setArguments([new Reference('.inner'), '$logger' => new Reference('logger')])
                    ->setDecoratedService($toolboxId),
            );
        }
    }
}
