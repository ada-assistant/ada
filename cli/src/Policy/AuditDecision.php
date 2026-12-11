<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

enum AuditDecision: string
{
    case Executed = 'executed';
    case RefusedPolicy = 'refused_policy';
    case RefusedNoApproval = 'refused_no_approval';
    case Error = 'error';
}
