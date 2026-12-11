<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

enum ToolState
{
    case Running;
    case Done;
    case Error;
}
