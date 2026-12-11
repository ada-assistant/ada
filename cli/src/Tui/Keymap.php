<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Tui;

/**
 * The keys that mean the same thing whichever widget has the focus (Ctrl+C, Ctrl+D, Escape, Ctrl+L, Ctrl+O, ↑/↓, Shift+Tab, Ctrl+R — each handler says by its return value whether it took the key). One listener on the Tui, which
 * runs before the focus manager and the focused widget: a handler returning true consumes the key.
 *
 * Keys are matched with the KeyParser of the Keybindings the Tui was built with, never a fresh one:
 * that parser is the one told when the terminal speaks the Kitty protocol.
 */
final class Keymap
{
    /** @var (\Closure(): bool)|null */
    private ?\Closure $onCtrlC = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onCtrlD = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onEscape = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onClearScreen = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onUp = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onDown = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onShiftTab = null;

    /** @var (\Closure(): bool)|null */
    private ?\Closure $onHistorySearch = null;
    private ?\Closure $onToggleSubtask = null;

    public function __construct(
        private readonly Tui $tui,
        private readonly Keybindings $keybindings,
    ) {
    }

    /**
     * The bindings both the Tui and the screen are built with. F6 / Shift+F6 cycle the focus over
     * every focusable widget — including the hidden settings list and prompt choices — so they are
     * unbound: the screen decides where the focus goes.
     */
    public static function sharedKeybindings(): Keybindings
    {
        return new Keybindings(['focus_next' => [], 'focus_previous' => []]);
    }

    /**
     * @param callable(): bool $handler
     */
    public function onCtrlC(callable $handler): static
    {
        $this->onCtrlC = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onCtrlD(callable $handler): static
    {
        $this->onCtrlD = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onEscape(callable $handler): static
    {
        $this->onEscape = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onClearScreen(callable $handler): static
    {
        $this->onClearScreen = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onUp(callable $handler): static
    {
        $this->onUp = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onDown(callable $handler): static
    {
        $this->onDown = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onShiftTab(callable $handler): static
    {
        $this->onShiftTab = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onHistorySearch(callable $handler): static
    {
        $this->onHistorySearch = $handler(...);

        return $this;
    }

    /**
     * @param callable(): bool $handler
     */
    public function onToggleSubtask(callable $handler): static
    {
        $this->onToggleSubtask = $handler(...);

        return $this;
    }

    public function install(): void
    {
        $this->tui->addListener(function (InputEvent $event): void {
            $parser = $this->keybindings->getParser();
            $data = $event->getData();

            // KeyParser::matches() takes a literal key identifier; Keybindings::matches() a
            // registered action name — 'ctrl+c' is never an action, so only the parser works here
            $handler = match (true) {
                $parser->matches($data, 'ctrl+c') => $this->onCtrlC,
                $parser->matches($data, 'ctrl+d') => $this->onCtrlD,
                $parser->matches($data, Key::ESCAPE) => $this->onEscape,
                $parser->matches($data, 'ctrl+l') => $this->onClearScreen,
                $parser->matches($data, Key::UP) => $this->onUp,
                $parser->matches($data, Key::DOWN) => $this->onDown,
                $parser->matches($data, 'shift+tab') => $this->onShiftTab,
                $parser->matches($data, 'ctrl+r') => $this->onHistorySearch,
                $parser->matches($data, 'ctrl+o') => $this->onToggleSubtask,
                default => null,
            };

            if (null !== $handler && $handler()) {
                $event->stopPropagation();
                // Tui::handleInput() returns before its own render request once a listener consumed the key
                $this->tui->requestRender();
            }
        });
    }
}
