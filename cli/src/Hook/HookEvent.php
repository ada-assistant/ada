<?php

declare(strict_types=1);

namespace Ada\Cli\Hook;

enum HookEvent: string
{
    case BeforeTool = 'before_tool';
    case AfterTool = 'after_tool';
    case TurnEnd = 'turn_end';
}
