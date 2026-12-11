<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

enum LoginStatus
{
    case NeedsServer;
    case AwaitingApproval;
    case Connected;
    case Failed;
}
