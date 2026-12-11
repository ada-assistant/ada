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

use App\Ai\Toolbox\ExplainingToolbox;
use App\Ai\Toolbox\McpToolbox;
use App\DependencyInjection\Compiler\ExplainingToolboxPass;
use App\DependencyInjection\Compiler\McpToolboxPass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The decoration order is decided by Symfony's own DecoratorServicePass, comparing the priority
 * each pass passes to setDecoratedService() — not by which compiler pass ran first (see
 * App\DependencyInjection\Compiler\McpToolboxPass's own docblock for the derivation). Locked down
 * here because the ordering that actually matters — ExplainingToolbox outermost, so it can explain
 * an MCP tool's failure to the model and cap its result size — is invisible in a diff and easy to
 * invert by accident (e.g. by copy-pasting ExplainingToolboxPass's own default priority).
 */
final class McpToolboxPassTest extends TestCase
{
    public function testExplainingToolboxWrapsMcpToolboxWhichWrapsTheRawToolbox(): void
    {
        $container = new ContainerBuilder();

        $toolbox = new Definition(Toolbox::class);
        $toolbox->addTag('ai.toolbox', ['name' => 'fast']);
        $container->setDefinition('ai.toolbox.fast', $toolbox);

        new ExplainingToolboxPass()->process($container);
        new McpToolboxPass()->process($container);
        new DecoratorServicePass()->process($container);

        // the id every other service references still resolves to the outermost decorator
        $outer = $container->getDefinition((string) $container->getAlias('ai.toolbox.fast'));
        self::assertSame(ExplainingToolbox::class, $outer->getClass());

        $middle = $container->findDefinition((string) $outer->getArgument(0));
        self::assertSame(McpToolbox::class, $middle->getClass());

        $inner = $container->findDefinition((string) $middle->getArgument(0));
        self::assertSame(Toolbox::class, $inner->getClass());
    }
}
