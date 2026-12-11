<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

/**
 * One line of the command panel: a built-in command or a custom one (then `$source` says where it
 * comes from).
 */
final readonly class SlashSuggestion
{
    public function __construct(
        public string $name,
        public string $description,
        public bool $takesArgument,
        public ?string $source = null,
    ) {
    }
}
