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

namespace App\Mcp;

/**
 * Sentinel class, never instantiated. An MCP tool's Symfony\AI\Platform\Tool\Tool needs a real PHP
 * class and method for its ExecutionReference — App\Ai\Round\ToolGatingRoundProcessor and
 * App\Ai\Round\SkillScopedToolRoundProcessor both call getReference()->getClass() on
 * every tool in the toolbox — but execution never reaches it: App\Ai\Toolbox\McpToolbox intercepts
 * every ToolCall whose name App\Mcp\McpCatalog resolves before the vendor Toolbox ever looks this
 * class up. The method exists because the vendor ValidateToolCallArgumentsListener reflects on the
 * reference of every replayed ToolCallArgumentsResolved. Excluded from the App\ service resource: it carries no behaviour to autowire.
 */
final class McpToolProxy
{
    public function __invoke(): never
    {
        throw new \LogicException('An MCP tool is executed by McpToolbox, never through its proxy.');
    }
}
