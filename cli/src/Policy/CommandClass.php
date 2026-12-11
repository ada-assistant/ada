<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

enum CommandClass
{
    case ReadOnly;
    case NeedsApproval;
    case Forbidden;
}
