<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

/**
 * What the session needs to know about the health of its stream, with no I/O and no clock of its
 * own — every method takes the time it is asked at.
 *
 * Two questions: after the stream dropped, when to try again (a backoff of baseDelay · 2ⁿ, capped), and
 * whether a turn has gone quiet for too long (stallSeconds without any event while one runs, said once
 * per turn).
 */
final class ConnectionMonitor
{
    private bool $dropped = false;
    private int $attempts = 0;
    private float $nextAttemptAt = 0.0;

    private bool $inTurn = false;
    private bool $stallWarned = false;
    private float $lastActivityAt = 0.0;

    public function __construct(
        private readonly float $stallSeconds = 90.0,
        private readonly float $baseDelay = 1.0,
        private readonly float $maxDelay = 30.0,
    ) {
    }

    public function stallSeconds(): float
    {
        return $this->stallSeconds;
    }

    public function isDropped(): bool
    {
        return $this->dropped;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    /**
     * Seconds to wait before the next reconnection attempt: 1, 2, 4, 8, 16, 30, 30, ….
     */
    public function nextDelay(): float
    {
        return min($this->maxDelay, $this->baseDelay * (2 ** $this->attempts));
    }

    /**
     * Anything arrived from the server: the stream is alive, and a quiet turn is not quiet any more.
     */
    public function noteEvent(float $now): void
    {
        $this->lastActivityAt = $now;
    }

    /**
     * @return bool true the first time of a sequence of drops, false while already dropped
     */
    public function noteDrop(float $now): bool
    {
        if ($this->dropped) {
            return false;
        }

        $this->dropped = true;
        $this->attempts = 0;
        $this->nextAttemptAt = $now + $this->nextDelay();

        return true;
    }

    public function shouldAttemptReconnect(float $now): bool
    {
        return $this->dropped && $now >= $this->nextAttemptAt;
    }

    public function noteReconnectAttempt(float $now): void
    {
        ++$this->attempts;
        $this->nextAttemptAt = $now + $this->nextDelay();
    }

    public function noteReconnected(float $now): void
    {
        $this->dropped = false;
        $this->attempts = 0;
        $this->lastActivityAt = $now;
    }

    public function turnStarted(float $now): void
    {
        $this->inTurn = true;
        $this->stallWarned = false;
        $this->lastActivityAt = $now;
    }

    public function turnEnded(): void
    {
        $this->inTurn = false;
    }

    /**
     * True once per turn, when it has been silent for stallSeconds.
     */
    public function shouldWarnStall(float $now): bool
    {
        if (!$this->inTurn || $this->stallWarned || $now - $this->lastActivityAt < $this->stallSeconds) {
            return false;
        }

        $this->stallWarned = true;

        return true;
    }
}
