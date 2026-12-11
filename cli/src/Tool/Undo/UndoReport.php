<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Undo;

final readonly class UndoReport
{
    /**
     * @param list<string>                $restored paths put back
     * @param list<array{string, string}> $skipped  path and why it was left as it is
     */
    public function __construct(
        public array $restored = [],
        public array $skipped = [],
    ) {
    }
}
