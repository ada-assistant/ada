<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Shell;

final readonly class ShellOutcome
{
    public function __construct(
        public string $command,
        public string $output = '',
        public ?int $exitCode = null,
        public bool $truncated = false,
        public bool $timedOut = false,
        // why the command did not run at all
        public ?string $refusal = null,
    ) {
    }
}
