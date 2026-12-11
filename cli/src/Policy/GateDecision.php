<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

use Ada\Cli\Api\Dto\PendingApproval;

/**
 * What the local policy says about an approval the server asked for. `$approval` carries the local
 * tool name (the server's is `device_<slug>_fs_write`, the policy and the ledger key on `fs_write`).
 */
final readonly class GateDecision
{
    /**
     * @param list<string>|null $suggestedPrefix the words a "don't ask again" could remember, when asking
     */
    private function __construct(
        public GateOutcome $outcome,
        public PendingApproval $approval,
        public ?PermissionRule $rule = null,
        public ?array $suggestedPrefix = null,
    ) {
    }

    public static function forbidden(PendingApproval $approval): self
    {
        return new self(GateOutcome::Forbidden, $approval);
    }

    public static function covered(PendingApproval $approval, PermissionRule $rule): self
    {
        return new self(GateOutcome::Covered, $approval, $rule);
    }

    /**
     * @param list<string>|null $suggestedPrefix
     */
    public static function ask(PendingApproval $approval, ?array $suggestedPrefix): self
    {
        return new self(GateOutcome::Ask, $approval, null, $suggestedPrefix);
    }
}
