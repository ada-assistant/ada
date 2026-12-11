<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Undo;

enum UndoKind
{
    case Write;
    case Move;
    case Delete;
    /** an item sent to the Trash: nothing is kept, `/undo` renames it back */
    case Trash;
    /** a change that went through but could not be snapshotted (too large), so `/undo` can only say so */
    case Irreversible;
}
