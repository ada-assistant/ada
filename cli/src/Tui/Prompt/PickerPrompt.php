<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;

/**
 * A plain list to pick one entry from — the conversation picker. Escape dismisses it.
 */
final class PickerPrompt implements PromptInterface
{
    /**
     * @param list<array{value: string, label: string, description?: string}> $items
     * @param \Closure(string, string): void                                  $onPick receives the value and the label
     */
    public function __construct(
        private readonly string $header,
        private readonly array $items,
        private readonly \Closure $onPick,
    ) {
    }

    public function header(): string
    {
        return $this->header;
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
        return $this->items;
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
        ($this->onPick)($value, $label);

        return PromptStep::finished();
    }

    public function onFreeText(string $text): PromptStep
    {
        return PromptStep::finished();
    }

    public function onKey(string $data, KeyParser $parser): bool
    {
        return false;
    }
}
