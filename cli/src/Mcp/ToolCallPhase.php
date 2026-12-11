<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

enum ToolCallPhase
{
    case Started;
    case Progress;
    case Finished;
}
