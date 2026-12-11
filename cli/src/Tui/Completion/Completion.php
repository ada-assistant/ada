<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

use Symfony\Component\Tui\Input\KeyParser;

/**
 * A panel of suggestions above the input, driven by the line being typed.
 */
interface Completion
{
    public function isOpen(): bool;

    public function close(): void;

    public function sync(string $line, bool $inputCaptured): void;

    public function handleKey(string $data, KeyParser $parser): ?CompletionAction;
}
