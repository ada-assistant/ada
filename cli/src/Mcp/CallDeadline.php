<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * Until when the server waits for the call being handled. What ada adds around a tool (the hooks,
 * a tool of a local MCP server) fits inside it: an answer the worker no longer waits for is a call
 * the model reads as failed, and makes again.
 */
final class CallDeadline
{
    // the server's default patience for a call (advanced.device.call_timeout), when it does not say
    public const int USUAL_SECONDS = 60;

    // what the server adds to a call's own `timeout` argument
    private const int OWN_TIMEOUT_MARGIN_SECONDS = 15;

    // the time an answer takes to travel back
    private const float TRAVEL_SECONDS = 5.0;

    private ?float $at = null;

    /**
     * @param array<string, mixed> $arguments
     */
    public function start(?int $serverSeconds, array $arguments): void
    {
        $usual = null !== $serverSeconds && $serverSeconds > 0 ? $serverSeconds : self::USUAL_SECONDS;
        $own = \is_int($arguments['timeout'] ?? null) && $arguments['timeout'] > 0 ? $arguments['timeout'] + self::OWN_TIMEOUT_MARGIN_SECONDS : 0;

        $this->at = microtime(true) + max($usual, $own) - self::TRAVEL_SECONDS;
    }

    /**
     * @return float the seconds left, at most `$wanted`, never under one
     */
    public function within(float $wanted): float
    {
        return null === $this->at ? $wanted : max(1.0, min($wanted, $this->at - microtime(true)));
    }
}
