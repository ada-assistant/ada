<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

enum TaskStatus: string
{
    case Running = 'running';
    case Exited = 'exited';
    case Killed = 'killed';
}
