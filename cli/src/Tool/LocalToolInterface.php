<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * One local MCP tool. `readOnly()` is what `POST /api/cli/session` announces as
 * `annotations.readOnlyHint` — the single bit App\Enum\McpTrustLevel::approvalFor() reads
 * server-side to decide whether a call needs a human's approval before it ever reaches
 * Ada\Cli\Mcp\LocalToolServer::handle(). Every implementation must also be re-checked by
 * Ada\Cli\Policy\LocalPolicy before it runs: the server's decision to ask is not this CLI's
 * decision to allow.
 */
interface LocalToolInterface
{
    public function name(): string;

    public function title(): ?string;

    public function description(): string;

    public function readOnly(): bool;

    /**
     * @return array<string, mixed> a JSON Schema object
     */
    public function inputSchema(): array;

    /**
     * @param array<string, mixed> $arguments
     *
     * @throws \Ada\Cli\Policy\PathRefusedException a path argument sits outside the workspace or is deny-listed
     * @throws ToolCallException                    any other application-level failure
     */
    public function call(array $arguments): string;
}
