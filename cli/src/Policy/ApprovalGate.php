<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Mcp\ToolRegistry;

/**
 * The one place an approval request meets the local policy, for the TUI (which asks a human when
 * nothing decides) and for `ada -p` (which has nobody to ask): a policy-forbidden command is refused
 * without bothering anyone, a call a remembered rule covers is approved, anything else needs a human.
 */
final class ApprovalGate
{
    public function __construct(
        private readonly PermissionRules $permissions,
        private readonly ToolRegistry $registry,
    ) {
    }

    public function decide(PendingApproval $approval): GateDecision
    {
        $approval = $approval->withToolName($this->registry->localName($approval->toolName));

        if ($this->permissions->forbids($approval->toolName, $approval->arguments)) {
            return GateDecision::forbidden($approval);
        }

        $rule = $this->permissions->coveringRule($approval->toolName, $approval->arguments);
        if (null !== $rule) {
            return GateDecision::covered($approval, $rule);
        }

        $prefix = PermissionRule::SHELL_RUN === $approval->toolName && true !== ($approval->arguments['background'] ?? false) ? $this->permissions->suggestPrefix((string) ($approval->arguments['command'] ?? '')) : null;

        return GateDecision::ask($approval, $prefix);
    }
}
