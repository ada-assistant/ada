<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

enum GateOutcome
{
    case Forbidden;
    case Covered;
    case Ask;
}
