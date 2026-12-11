<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

enum CompletionAction
{
    /** the panel took the key (moving the selection); nothing else to do */
    case Consumed;

    /** Tab: write the selected command into the input */
    case Fill;

    /** Enter: run the selected command */
    case Submit;
}
