<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * The one conversation this running `ada` process is currently attached to — set once the
 * conversation is opened (`POST /api/cli/conversations`) or resumed (`--resume`). The MCP wire
 * protocol carries no notion of "conversation"; ApprovalLedger keys on it, so ToolCallHandler
 * needs a place to read it from that is neither the JSON-RPC payload nor a constructor argument
 * fixed before the conversation exists.
 *
 * $isPublic mirrors ConversationSnapshot::isPublic() for the same reason: LocalPolicy's public-tier
 * guard runs per tool call, deep inside ToolCallHandler, which has no other way to know the current
 * tier's privacy than through this handle.
 */
final class ConversationHandle
{
    private ?string $uuid = null;
    private bool $isPublic = false;

    public function set(string $uuid, bool $isPublic = false): void
    {
        $this->uuid = $uuid;
        $this->isPublic = $isPublic;
    }

    public function uuid(): ?string
    {
        return $this->uuid;
    }

    public function require(): string
    {
        return $this->uuid ?? throw new \LogicException('No conversation is open yet.');
    }

    public function isPublic(): bool
    {
        return $this->isPublic;
    }
}
