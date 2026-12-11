<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

/**
 * What a prompt asks the controller to do once it has handled an answer.
 */
final readonly class PromptStep
{
    private function __construct(
        public bool $finished,
        public ?string $freeTextPlaceholder,
    ) {
    }

    /** the prompt changed (the next question, another tab): draw it again */
    public static function continue(): self
    {
        return new self(false, null);
    }

    public static function finished(): self
    {
        return new self(true, null);
    }

    /** the answer is typed in the input, not picked from the list */
    public static function freeText(string $placeholder): self
    {
        return new self(false, $placeholder);
    }
}
