<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * Whether the conversation is in plan mode: LocalPolicy refuses every tool that is not read-only
 * until the user approves a plan. A shared handle, not a setting: the policy is built once and the
 * mode flips while the session runs. The tools stay announced, so the server's `tools[]` never moves.
 */
final class PlanMode
{
    private bool $active = false;

    public function isActive(): bool
    {
        return $this->active;
    }

    public function enter(): void
    {
        $this->active = true;
    }

    public function leave(): void
    {
        $this->active = false;
    }
}
