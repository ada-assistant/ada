<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

/**
 * Which local tools `ada -p` announces: none by default, the read-only ones with `--tools`, and the
 * ones a flag pre-approved (`--allow-edits`, `--allow`) — a write tool is only ever offered together
 * with the approval that makes it usable, since nobody can be asked.
 */
final readonly class PrintToolOptions
{
    public function __construct(
        public bool $readOnly = false,
        public bool $writes = false,
        public bool $shell = false,
        public bool $noSandbox = false,
        public bool $readAnywhere = false,
    ) {
    }

    public function enabled(): bool
    {
        return $this->readOnly || $this->writes || $this->shell || $this->readAnywhere;
    }
}
