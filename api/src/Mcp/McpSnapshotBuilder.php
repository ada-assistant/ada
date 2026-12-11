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

use App\Mcp\Exception\McpException;

/**
 * Validates and normalizes a raw list of tools (already fetched, over whatever channel) into the
 * snapshot shape stored on RemoteToolSourceInterface::getToolsSnapshot(). Deliberately pure — no
 * network, no persistence: `POST /api/cli/session`'s raw tools are handed directly by the CLI, no
 * connection is ever made.
 *
 * @phpstan-import-type RemoteToolSnapshot from RemoteToolSourceInterface
 */
final class McpSnapshotBuilder
{
    // a pathological source's description must not blow the per-tool budget every other Ada tool
    // schema respects (see ExplainingToolbox's own MAX_RESULT_LENGTH for the same idea downstream)
    private const int MAX_DESCRIPTION_CHARS = 2000;

    /**
     * @param list<array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}> $rawTools
     *
     * @return list<RemoteToolSnapshot>
     */
    public static function build(RemoteToolSourceInterface $source, array $rawTools): array
    {
        $snapshot = [];
        $seen = [];

        foreach ($rawTools as $rawTool) {
            $name = McpToolNaming::toolName($source, $rawTool['name']);

            if (!McpToolNaming::isValid($name)) {
                throw McpException::invalidToolName($source, $rawTool['name'], $name);
            }

            if (isset($seen[$name])) {
                throw McpException::duplicateToolName($source, $name);
            }
            $seen[$name] = true;

            $snapshot[] = [
                'name' => $rawTool['name'],
                'title' => $rawTool['title'],
                'description' => null !== $rawTool['description'] ? mb_substr($rawTool['description'], 0, self::MAX_DESCRIPTION_CHARS) : null,
                'input_schema' => $rawTool['input_schema'],
                'read_only' => $rawTool['read_only'],
            ];
        }

        // deterministic order: it feeds McpCatalog::tools(), which App\Ai\Toolbox\McpToolbox
        // appends to the toolbox, and the tool block of the prompt must not move between turns
        usort($snapshot, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $snapshot;
    }
}
