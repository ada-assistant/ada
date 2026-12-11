<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * A fatal, startup-time policy failure (an unusable workspace root) — as opposed to
 * PathRefusedException, which a tool call catches and turns into an MCP error result instead of
 * aborting the process.
 */
class PolicyException extends \RuntimeException
{
}
