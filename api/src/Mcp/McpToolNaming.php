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
 * Deterministic naming, shared by App\Mcp\McpSnapshotBuilder (which validates it) and
 * App\Mcp\McpCatalog (which applies it) — never inverted: McpCatalog keeps its own name => (source,
 * raw name) index built while it already has both sides at hand, rather than parsing a qualified
 * name back apart (ambiguous the moment either a slug or a raw tool name contains an underscore).
 */
final class McpToolNaming
{
    // the function-name limit every OpenAI-compatible backend enforces
    private const int MAX_TOOL_NAME_LENGTH = 64;

    public static function toolName(RemoteToolSourceInterface $source, string $rawName): string
    {
        // the slug's own hyphens (NAME_PATTERN allows them) become underscores here, matching the
        // underscore convention every other Ada tool name already uses (weather_forecast, …)
        return \sprintf('%s_%s_%s', $source->toolPrefix(), str_replace('-', '_', (string) $source->getSlug()), $rawName);
    }

    public static function skillId(RemoteToolSourceInterface $source): string
    {
        return $source->toolPrefix().'-'.$source->getSlug();
    }

    public static function isValid(string $qualifiedToolName): bool
    {
        return \strlen($qualifiedToolName) <= self::MAX_TOOL_NAME_LENGTH
            && 1 === preg_match('/^[a-zA-Z0-9_-]+$/', $qualifiedToolName);
    }
}
