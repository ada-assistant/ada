<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Config\Settings;

/**
 * The gate every incoming `tools/call` passes through before a tool ever runs — the server
 * decides when to ask the human, the CLI decides what is possible at all. A
 * read-only tool always proceeds; anything else needs a matching entry in the ApprovalLedger,
 * and `shell_run` additionally clears the CommandPolicy even once approved (§5.4 — approval and
 * "not a catastrophic command" are independent checks).
 *
 * The public-tier guard (SettingKey::BlockToolsOnPublicTier, on by default) runs first and applies
 * to every tool, read-only included: the server already refuses to hand local tools to a public
 * tier at all (App\Mcp\McpCatalog::deviceSource()), but the CLI never trusts the server for what is
 * possible — this is the client's own, independent copy of that same rule.
 */
final readonly class LocalPolicy
{
    public function __construct(
        private ApprovalLedger $ledger,
        private CommandPolicy $commandPolicy,
        private Settings $settings = new Settings(),
        private bool $readOnlyMode = false,
        private PlanMode $planMode = new PlanMode(),
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function authorize(string $conversationUuid, string $toolName, bool $readOnly, array $arguments, bool $tierIsPublic = false): ?PolicyRefusal
    {
        if ($tierIsPublic && $this->settings->blockToolsOnPublicTier()) {
            return new PolicyRefusal(
                'refused by local policy: the active tier is not private, local tools are blocked',
                AuditDecision::RefusedPolicy,
            );
        }

        if ($readOnly) {
            return null;
        }

        // `--read-only`: the registry already hides every writing tool, this is the net under it
        if ($this->readOnlyMode) {
            return new PolicyRefusal(
                'refused by local policy: this session is read-only',
                AuditDecision::RefusedPolicy,
            );
        }

        // the net under the model's good will: a replayed write is refused even if the server approved it,
        // and the approval is left unspent
        if ($this->planMode->isActive()) {
            return new PolicyRefusal(
                'plan mode: propose a plan first with plan_propose; writing tools and shell_run are refused until the user approves it',
                AuditDecision::RefusedPolicy,
            );
        }

        if (!$this->ledger->consume($conversationUuid, $toolName, $arguments)) {
            return new PolicyRefusal(
                'refused by local policy: no matching human approval was recorded for this exact tool call',
                AuditDecision::RefusedNoApproval,
            );
        }

        if ('shell_run' === $toolName && !$this->commandPolicy->isAllowed((string) ($arguments['command'] ?? ''))) {
            return new PolicyRefusal(
                'refused by local policy: this command is blocked outright, approval notwithstanding',
                AuditDecision::RefusedPolicy,
            );
        }

        return null;
    }
}
