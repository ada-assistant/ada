<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Slash;

use Ada\Cli\Tui\SlashCommand;
use Ada\Cli\Tui\SlashCommandName;

/**
 * Runs the handler registered for a submitted `/command`. SlashCommandName stays the registry of
 * what exists (name, description, argument); this only maps each case to what it does. A name the enum
 * does not know is looked up among the custom commands before it is reported unknown.
 */
final class SlashCommandDispatcher
{
    /** @var array<string, \Closure(string): void> */
    private array $handlers = [];

    private ?CustomCommands $customCommands = null;

    /** @var (\Closure(CustomCommand, string): void)|null */
    private ?\Closure $customHandler = null;

    /**
     * @param \Closure(string): void $onUnknown receives the name that matched no command
     */
    public function __construct(private readonly \Closure $onUnknown)
    {
    }

    /**
     * @param callable(string): void $handler receives the argument, trimmed ('' when there is none)
     */
    public function register(SlashCommandName $command, callable $handler): static
    {
        $this->handlers[$command->value] = $handler(...);

        return $this;
    }

    /**
     * @param callable(CustomCommand, string): void $handler receives the command and its argument
     */
    public function withCustomCommands(CustomCommands $commands, callable $handler): static
    {
        $this->customCommands = $commands;
        $this->customHandler = $handler(...);

        return $this;
    }

    /**
     * @return bool false when the line is not a slash command at all
     */
    public function dispatch(string $line): bool
    {
        $slash = SlashCommand::parse($line);
        if (null === $slash) {
            return false;
        }

        $command = SlashCommandName::tryFrom($slash['name']);
        if (null === $command) {
            $custom = $this->customCommands?->find($slash['name']);
            if (null === $custom && null !== $this->customCommands) {
                // a file added since the chat opened
                $this->customCommands->reload();
                $custom = $this->customCommands->find($slash['name']);
            }
            if (null !== $custom && null !== $this->customHandler) {
                ($this->customHandler)($custom, $slash['argument']);

                return true;
            }

            ($this->onUnknown)($slash['name']);

            return true;
        }

        ($this->handlers[$command->value] ?? throw new \LogicException(\sprintf('No handler registered for /%s.', $command->value)))($slash['argument']);

        return true;
    }

    /**
     * A command added to the enum without a handler is a bug found at construction, not when a user
     * first types it.
     */
    public function assertComplete(): void
    {
        $missing = array_filter(
            SlashCommandName::cases(),
            fn (SlashCommandName $command): bool => !isset($this->handlers[$command->value]),
        );

        if ([] !== $missing) {
            throw new \LogicException('No handler registered for: '.implode(', ', array_map(static fn (SlashCommandName $c): string => '/'.$c->value, $missing)).'.');
        }
    }
}
