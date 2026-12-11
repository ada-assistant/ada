<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;

/**
 * Ctrl+R: the past inputs, filtered by what is typed while the picker is open. Picking one hands it
 * back to be placed in the input; Escape leaves everything as it was.
 */
final class HistorySearchPrompt implements PromptInterface
{
    private const int MAX_RESULTS = 50;
    private const int LABEL_LENGTH = 100;

    private string $query = '';

    /**
     * @param list<string>           $entries the newest first
     * @param \Closure(string): void $onPick  receives the entry as it was typed
     */
    public function __construct(
        private readonly array $entries,
        private readonly \Closure $onPick,
    ) {
    }

    public function header(): string
    {
        $query = TerminalText::sanitize($this->query);

        return 'Search history: '.$query.('' !== $query && [] === $this->matches() ? ' (no match)' : '');
    }

    public function headerStyle(): ?Style
    {
        return null;
    }

    public function tabBar(): ?string
    {
        return null;
    }

    public function items(): array
    {
        $items = [];
        foreach ($this->matches() as $index => $entry) {
            $label = TerminalText::sanitize(str_replace(["\r\n", "\n"], ' ⏎ ', $entry));
            $items[] = [
                'value' => (string) $index,
                'label' => mb_strlen($label) > self::LABEL_LENGTH ? mb_substr($label, 0, self::LABEL_LENGTH - 1).'…' : $label,
            ];
        }

        return $items;
    }

    public function selectedIndex(): ?int
    {
        return null;
    }

    public function status(): ?string
    {
        return null;
    }

    public function notification(): ?array
    {
        return null;
    }

    public function isCancellable(): bool
    {
        return true;
    }

    public function onSelect(string $value, string $label): PromptStep
    {
        $entry = $this->entries[(int) $value] ?? null;
        if (null !== $entry) {
            ($this->onPick)($entry);
        }

        return PromptStep::finished();
    }

    public function onFreeText(string $text): PromptStep
    {
        return PromptStep::finished();
    }

    public function onKey(string $data, KeyParser $parser): bool
    {
        if ($parser->matches($data, Key::BACKSPACE)) {
            if ('' === $this->query) {
                return false;
            }
            $this->query = mb_substr($this->query, 0, -1);

            return true;
        }

        $text = $parser->decodePrintable($data) ?? (1 === preg_match('/^[^\x00-\x1f\x7f]+$/u', $data) ? $data : null);
        if (null === $text) {
            return false;
        }

        $this->query .= $text;

        return true;
    }

    /**
     * @return array<int, string> the entries holding the query, by their place in the full list
     */
    private function matches(): array
    {
        $matches = [];
        foreach ($this->entries as $index => $entry) {
            if ('' === $this->query || false !== mb_stripos($entry, $this->query)) {
                $matches[$index] = $entry;
                if (\count($matches) >= self::MAX_RESULTS) {
                    break;
                }
            }
        }

        return $matches;
    }
}
