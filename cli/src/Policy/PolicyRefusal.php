<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * What LocalPolicy::authorize() returns instead of a bare string — carrying the AuditDecision
 * alongside the message so the caller does not have to re-derive "which of the two refusal
 * reasons was this" from free text.
 */
final readonly class PolicyRefusal
{
    public function __construct(
        public string $message,
        public AuditDecision $decision,
    ) {
    }
}
