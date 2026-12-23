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

namespace App\Tool\Support;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Mcp\McpCatalog;

/**
 * Resolves a tool *name* to its ToolMetadata. Fed by ToolMetadataPass from each tool's #[AsTool]
 * attribute; an undeclared name falls back to a generic wrench.
 *
 * Anything holding a Symfony\AI\Platform\Tool\Tool reads ToolMetadata::fromTool() instead — this
 * exists for the two consumers that only ever have a name: the Mercure publisher (which also
 * renders the two synthetic activities below) and Chat::approveTool(), which reads a tool name
 * back from a persisted approval row.
 *
 * @phpstan-import-type MetadataArray from ToolMetadata
 */
final class ToolMetadataRegistry
{
    // not real tools: AssistantStreamer emits this name itself. Only label and icon are ever
    // read for them — they are never a tool call, so their policy fields mean nothing.
    private const array SYNTHETIC = [
        'reasoning' => ['tool.activity.reasoning', 'lucide:sparkles'],
    ];

    /**
     * @param array<string, MetadataArray> $metadata tool name => metadata, set by ToolMetadataPass
     * @param ?McpCatalog                  $mcp      nullable so tests can build this without a container;
     *                                               only real callers get a live catalog to consult
     */
    public function __construct(
        private array $metadata = [],
        private ?McpCatalog $mcp = null,
    ) {
    }

    /**
     * @return list<string> the tools of the core, by name
     */
    public function names(): array
    {
        $names = array_keys($this->metadata);
        sort($names);

        return $names;
    }

    public function has(string $name): bool
    {
        return isset($this->metadata[$name]);
    }

    public function forTool(string $name): ToolMetadata
    {
        if (isset($this->metadata[$name])) {
            return ToolMetadata::fromArray($this->metadata[$name]);
        }

        if (isset(self::SYNTHETIC[$name])) {
            [$label, $icon] = self::SYNTHETIC[$name];

            return new ToolMetadata($label, $icon, PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE);
        }

        // an MCP tool is never in $metadata: it has no #[AsTool] attribute for ToolMetadataPass to
        // read, so a synthesized ToolMetadata is the only source — without this, both the "Using
        // …" bubble and Chat::approveTool()'s reconstructed approval row would show a bare wrench
        $mcpMetadata = $this->mcp?->metadataFor($name);
        if (null !== $mcpMetadata) {
            return $mcpMetadata;
        }

        return ToolMetadata::fallback();
    }

    /**
     * Whether approving this tool once covers the whole conversation. Read from a persisted
     * approval row, which holds a name and not a definition — hence the lookup by name.
     */
    public function isStickyForConversation(string $name): bool
    {
        return $this->forTool($name)->sticky;
    }
}
