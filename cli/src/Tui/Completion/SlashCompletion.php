<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Completion;

use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\Slash\CustomCommand;
use Ada\Cli\Tui\Slash\CustomCommands;
use Ada\Cli\Tui\SlashCommand;
use Ada\Cli\Tui\SlashCommandName;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\KeyParser;

/**
 * The panel of command suggestions above the input while a `/command` name is being typed.
 */
final class SlashCompletion implements Completion
{
    private bool $open = false;

    public function __construct(
        private readonly ChatLayout $layout,
        private readonly CustomCommands $customCommands,
    ) {
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * Recomputes the panel from the current line — closed while another prompt owns the input (the
     * line is a free-text answer), on a non-command line, or once the command name is followed by a
     * space (an argument is being typed, not a command name).
     */
    public function sync(string $line, bool $inputCaptured): void
    {
        $prefix = $inputCaptured ? null : SlashCommand::completionPrefix($line);
        $matches = null === $prefix ? [] : $this->suggestions($prefix);

        if ([] === $matches) {
            $this->close();

            return;
        }

        $this->layout->completionChoices->setItems(array_map(
            static fn (SlashSuggestion $suggestion): array => [
                'value' => $suggestion->name,
                'label' => '/'.$suggestion->name,
                'description' => null === $suggestion->source
                    ? $suggestion->description
                    : TerminalText::sanitize(trim($suggestion->description.' · custom, '.$suggestion->source, ' ·')),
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
     * The highlighted command; still readable right after handleKey() closed the panel.
     */
    public function selected(): ?SlashSuggestion
    {
        $item = $this->layout->completionChoices->getSelectedItem();
        if (null === $item) {
            return null;
        }

        return $this->suggestions($item['value'], exact: true)[0] ?? null;
    }

    /**
     * @return list<SlashSuggestion> built-in commands first, then the custom ones
     */
    private function suggestions(string $prefix, bool $exact = false): array
    {
        $suggestions = [
            ...array_map(
                static fn (SlashCommandName $command): SlashSuggestion => new SlashSuggestion($command->value, $command->description(), null !== $command->argumentHint()),
                SlashCommandName::matching($prefix),
            ),
            ...array_map(
                static fn (CustomCommand $command): SlashSuggestion => new SlashSuggestion($command->name, $command->description ?? '', $command->takesArguments(), $command->source),
                $this->customCommands->matching($prefix),
            ),
        ];

        return $exact ? array_values(array_filter($suggestions, static fn (SlashSuggestion $s): bool => $s->name === $prefix)) : $suggestions;
    }

    public function handleKey(string $data, KeyParser $parser): ?CompletionAction
    {
        if (!$this->open) {
            return null;
        }

        if ($parser->matches($data, Key::UP) || $parser->matches($data, Key::DOWN)) {
            $this->layout->completionChoices->handleInput($data);

            return CompletionAction::Consumed;
        }

        $action = match (true) {
            $parser->matches($data, Key::TAB) => CompletionAction::Fill,
            $parser->matches($data, Key::ENTER) => CompletionAction::Submit,
            default => null,
        };

        if (null === $action) {
            return null;
        }

        if (null === $this->selected()) {
            return CompletionAction::Consumed;
        }

        $this->close();

        return $action;
    }
}
