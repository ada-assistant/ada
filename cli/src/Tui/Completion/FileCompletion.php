<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

use Ada\Cli\Agent\FileIndex;
use Ada\Cli\Agent\FileMentions;
use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\KeyParser;

/**
 * The panel of paths above the input while an `@mention` ends the line. The editor exposes no cursor,
 * so only the last token of the line can be completed.
 */
final class FileCompletion implements Completion
{
    private bool $open = false;

    public function __construct(
        private readonly ChatLayout $layout,
        private readonly FileIndex $index,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function sync(string $line, bool $inputCaptured): void
    {
        $query = $inputCaptured ? null : FileMentions::lastToken($line);
        $matches = null === $query ? [] : $this->index->search($query);

        if ([] === $matches) {
            $this->close();

            return;
        }

        $this->layout->completionChoices->setItems(array_map(
            static fn (array $match): array => [
                'value' => ($match['directory'] ? 'd:' : 'f:').$match['path'],
                'label' => TerminalText::sanitize('@'.$match['path']).($match['directory'] ? '/' : ''),
            ],
            $matches,
        ));
        $this->open = true;
        $this->layout->showCompletion(true);
    }

    public function close(): void
    {
        if (!$this->open) {
            return;
        }

        $this->open = false;
        $this->layout->showCompletion(false);
    }

    /**
     * The line with its last mention replaced by the highlighted path; still readable right after
     * handleKey() closed the panel.
     */
    public function fill(string $line): ?string
    {
        $item = $this->layout->completionChoices->getSelectedItem();
        if (null === $item) {
            return null;
        }

        return FileMentions::replaceLastToken($line, substr($item['value'], 2), 'd' === $item['value'][0]);
    }

    /**
     * Enter inserts like Tab does: the message is only sent by the Enter that follows.
     */
    public function handleKey(string $data, KeyParser $parser): ?CompletionAction
    {
        if (!$this->open) {
            return null;
        }

        if ($parser->matches($data, Key::UP) || $parser->matches($data, Key::DOWN)) {
            $this->layout->completionChoices->handleInput($data);

            return CompletionAction::Consumed;
        }

        if (!$parser->matches($data, Key::TAB) && !$parser->matches($data, Key::ENTER)) {
            return null;
        }

        // a directory keeps the panel open: its content is next; the sync after the fill decides
        $this->close();

        return CompletionAction::Fill;
    }
}
