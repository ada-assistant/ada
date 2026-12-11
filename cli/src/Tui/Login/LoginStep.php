<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Login;

enum LoginStep
{
    /** no usable server yet: ask for one */
    case NeedsServer;

    /** the device code is shown, waiting for the user to approve it */
    case Started;

    /** the server was accepted but the flow could not start */
    case Failed;
}
