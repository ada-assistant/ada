<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;

/**
 * Something the user must answer by picking from a list: what to draw (header, tabs, items) and what
 * each answer does. The PromptController owns the widgets and the focus.
 */
interface PromptInterface
{
    public function header(): string;

    public function headerStyle(): ?Style;

    public function tabBar(): ?string;

    /**
     * @return list<array{value: string, label: string, description?: string}>
     */
    public function items(): array;

    public function selectedIndex(): ?int;

    /** shown in the status bar while the prompt waits */
    public function status(): ?string;

    /**
     * Set by a prompt the turn waits on: `kind` is what it waits for.
     *
     * @return array{title: string, body: string, kind: ProgramBlockKind}|null
     */
    public function notification(): ?array;

    /** an approval needs an explicit answer; a picker or a question can be dismissed */
    public function isCancellable(): bool;

    public function onSelect(string $value, string $label): PromptStep;

    public function onFreeText(string $text): PromptStep;

    /** true when the key changed the prompt (and it must be drawn again) */
    public function onKey(string $data, KeyParser $parser): bool;
}
