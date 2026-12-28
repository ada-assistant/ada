<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Input;

use Ada\Cli\Tool\Shell\Interruption;

/**
 * While a local command runs the chat's loop does not: its keys are read here. Esc and Ctrl+C stop
 * the command; anything else was typed for later and is handed back to the chat once it resumes.
 */
final class CancelKeyWatcher
{
    private string $typedAhead = '';

    /**
     * @param (\Closure(): string)|null $read what is waiting on the terminal, '' when nothing is; the real stdin by default
     */
    public function __construct(private readonly Interruption $interruption, private readonly ?\Closure $read = null)
    {
    }

    public function __invoke(): void
    {
        $data = ($this->read ?? self::readTerminal(...))();
        if ('' === $data) {
            return;
        }

        if (self::isCancel($data)) {
            $this->interruption->request();

            return;
        }

        $this->typedAhead .= $data;
    }

    public function takeTypedAhead(): string
    {
        [$typed, $this->typedAhead] = [$this->typedAhead, ''];

        return $typed;
    }

    // Esc alone or Ctrl+C, as a legacy byte or in the Kitty keyboard protocol; an arrow key also starts with Esc
    private static function isCancel(string $data): bool
    {
        return "\x1b" === $data || str_contains($data, "\x03") || 1 === preg_match('/\x1b\[(?:27|99;5)(?:[;:]\d+)*u/', $data);
    }

    private static function readTerminal(): string
    {
        if (!\defined('STDIN') || !stream_isatty(\STDIN)) {
            return '';
        }

        $read = [\STDIN];
        $write = $except = null;
        if (0 === (int) @stream_select($read, $write, $except, 0, 0)) {
            return '';
        }

        return (string) @fread(\STDIN, 4096);
    }
}
