<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

/**
 * The plan the model proposed through `plan_propose` and the user has not decided on yet — the twin
 * of PendingQuestion: the tool returns at once, the decision is the next user message. `$fresh` is
 * consumed once by the session, which turns it into a `cli.plan` event.
 */
final class PendingPlan
{
    private ?string $plan = null;
    private ?string $conversation = null;
    private bool $fresh = false;

    public function propose(string $conversation, string $plan): void
    {
        $this->plan = $plan;
        $this->conversation = $conversation;
        $this->fresh = true;
    }

    public function plan(?string $conversation): ?string
    {
        return null !== $conversation && $conversation === $this->conversation ? $this->plan : null;
    }

    /**
     * @return string|null the plan proposed since the last call, once
     */
    public function takeFresh(): ?string
    {
        if (!$this->fresh) {
            return null;
        }
        $this->fresh = false;

        return $this->plan;
    }

    public function clear(): void
    {
        $this->plan = null;
        $this->conversation = null;
        $this->fresh = false;
    }
}
