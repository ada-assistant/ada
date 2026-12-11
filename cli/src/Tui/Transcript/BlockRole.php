<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

enum BlockRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
    case System = 'system';
    case Error = 'error';
}
