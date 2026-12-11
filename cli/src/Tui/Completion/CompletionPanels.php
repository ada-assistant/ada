<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

use Symfony\Component\Tui\Input\KeyParser;

/**
 * The slash and the file panels share one widget: this keeps exactly one of them open, `/` first.
 */
final class CompletionPanels implements Completion
{
    public function __construct(
        public readonly SlashCompletion $slash,
        public readonly FileCompletion $file,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->slash->isOpen() || $this->file->isOpen();
    }

    public function close(): void
    {
        $this->slash->close();
        $this->file->close();
    }

    public function sync(string $line, bool $inputCaptured): void
    {
        if (str_starts_with($line, '/') && !$inputCaptured) {
            $this->file->close();
            $this->slash->sync($line, $inputCaptured);

            return;
        }

        $this->slash->close();
        $this->file->sync($line, $inputCaptured);
    }

    public function handleKey(string $data, KeyParser $parser): ?CompletionAction
    {
        return $this->slash->handleKey($data, $parser) ?? $this->file->handleKey($data, $parser);
    }
}
