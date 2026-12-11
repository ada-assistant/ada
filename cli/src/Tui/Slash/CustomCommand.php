<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Slash;

/**
 * A prompt the user saved as a Markdown file and runs with `/name [arguments]`.
 */
final readonly class CustomCommand
{
    public const string PROJECT = 'project';
    public const string USER = 'user';

    private const string PLACEHOLDER = '$ARGUMENTS';

    /**
     * @param self::PROJECT|self::USER $source
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public string $body,
        public string $source,
    ) {
    }

    public function takesArguments(): bool
    {
        return str_contains($this->body, self::PLACEHOLDER);
    }

    /**
     * Arguments typed for a command without a placeholder follow the prompt rather than vanish.
     */
    public function expand(string $arguments): string
    {
        if ($this->takesArguments()) {
            return str_replace(self::PLACEHOLDER, $arguments, $this->body);
        }

        return '' === $arguments ? $this->body : $this->body."\n\n".$arguments;
    }
}
