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

use App\Ai\Toolbox\McpToolbox;
use App\Mcp\ConnectorAuthNotifier;
use App\Mcp\McpCatalog;
use App\Mcp\McpConnectionPool;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps every agent toolbox in McpToolbox, the same way ExplainingToolboxPass wraps it in
 * ExplainingToolbox — both decorate the same 'ai.toolbox.<tier>' id, so Symfony's own
 * DecoratorServicePass (not either pass's registration order) is what decides the final chain, by
 * comparing the priority each passes to setDecoratedService(). ExplainingToolboxPass uses the
 * default (0); this one uses 10 — a *higher* decoration priority is resolved *first*, i.e. closer
 * to the raw vendor Toolbox, so the resulting chain is:
 *
 *   ExplainingToolbox (0, outermost) -> McpToolbox (10) -> vendor Toolbox (innermost)
 *
 * which is the order that matters: MCP tool failures still get explained to the model and the
 * 20k-char result cap still applies, because ExplainingToolbox sees them on their way out.
 */
final class McpToolboxPass implements CompilerPassInterface
{
    private const int DECORATION_PRIORITY = 10;

    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('ai.toolbox')) as $toolboxId) {
            $container->setDefinition(
                'app.ai.mcp_toolbox.'.$toolboxId,
                (new Definition(McpToolbox::class))
                    ->setArguments([
                        new Reference('.inner'),
                        new Reference(McpCatalog::class),
                        new Reference(McpConnectionPool::class),
                        new Reference('event_dispatcher'),
                        new Reference(ConnectorAuthNotifier::class),
                        new Reference('logger'),
                    ])
                    ->setDecoratedService($toolboxId, priority: self::DECORATION_PRIORITY),
            );
        }
    }
}
