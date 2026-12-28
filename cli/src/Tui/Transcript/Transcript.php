<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\WelcomeBanner;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * The scrolling conversation. Each block owns one widget, created once and never detached:
 * MarkdownWidget caches its render per (text, columns), so rebuilding the container on every
 * streamed delta threw that cache away for the whole history.
 * clear() is the only place the container is emptied.
 *
 * Every text is model- or server-controlled (a resumed conversation's stored messages, the
 * assistant's streamed output), so TerminalText::sanitize() is applied here, once, before it
 * reaches a widget.
 */
final class Transcript
{
    private const string USER_MESSAGE_BACKGROUND = 'bright_black';

    /** @var list<TranscriptBlock> */
    private array $blocks = [];

    /** @var list<ToolBlock> */
    private array $tools = [];

    /** @var list<SubtaskBlock> */
    private array $subtasks = [];

    private ?MarkdownWidget $streamMarkdown = null;
    private ?ContainerWidget $streamWidget = null;

    public function __construct(
        private readonly ContainerWidget $container,
        private readonly WelcomeBanner $welcome,
    ) {
        $this->container->add($this->welcome->widget());
    }

    public function addUser(string $text): void
    {
        $this->append(BlockRole::User, $text);
    }

    public function addAssistant(string $text): void
    {
        $this->append(BlockRole::Assistant, $text);
    }

    public function addSystem(string $text): void
    {
        $this->append(BlockRole::System, $text);
    }

    public function addError(string $text): void
    {
        $this->append(BlockRole::Error, $text);
    }

    /**
     * A tool call starts: its line appears right away, running. $key is how the end finds it again.
     */
    public function beginTool(string $key, string $label, ?string $detail): void
    {
        $block = new ToolBlock($key, $label, $detail, new TextWidget(''));
        $this->tools[] = $block;
        $this->place($block->widget());
    }

    /**
     * What the most recent call still running under $key has printed last.
     *
     * @param list<string> $lines
     */
    public function progressTool(string $key, array $lines): void
    {
        foreach (array_reverse($this->tools) as $block) {
            if ($block->key === $key && $block->isRunning()) {
                $block->setOutput($lines);

                return;
            }
        }
    }

    /**
     * The most recent call still running under $key ends.
     */
    public function finishTool(string $key, ?string $summary, bool $isError, ?float $durationMs = null): void
    {
        foreach (array_reverse($this->tools) as $block) {
            if ($block->key === $key && $block->isRunning()) {
                $block->finish($summary, $isError, $durationMs);

                return;
            }
        }
    }

    /**
     * A call a delegated sub-task makes: it joins the sub-task's one line, opened by its first call.
     */
    public function subtaskCall(ToolCallReport $report): void
    {
        $block = end($this->subtasks) ?: null;
        if (null === $block || !$block->isOpen()) {
            $block = new SubtaskBlock(new TextWidget(''));
            $this->subtasks[] = $block;
            $this->place($block->widget());
        }

        $block->record($report);
    }

    public function closeSubtask(): void
    {
        $block = end($this->subtasks) ?: null;
        if (null !== $block && $block->isOpen()) {
            $block->close();
        }
    }

    /**
     * Lists, or hides again, the calls of the latest sub-task; false when there is none to show.
     */
    public function toggleSubtask(): bool
    {
        $block = end($this->subtasks) ?: null;
        $block?->toggle();

        return null !== $block;
    }

    /**
     * @return list<ToolBlock>
     */
    public function toolBlocks(): array
    {
        return $this->tools;
    }

    /**
     * The in-flight answer of the current turn, accumulated text included: one widget created on the
     * first non-empty text and updated in place afterwards. Empty text drops it.
     */
    public function setStream(string $text): void
    {
        if ('' === $text) {
            $this->clearStream();

            return;
        }

        $text = TerminalText::sanitize($text);

        if (null === $this->streamMarkdown) {
            $this->streamMarkdown = new MarkdownWidget($text);
            $this->streamWidget = (new ContainerWidget())->add($this->streamMarkdown);
            $this->container->add($this->streamWidget);

            return;
        }

        $this->streamMarkdown->setText($text);
    }

    /**
     * Freezes the in-flight answer as an assistant block — the same widget, so nothing is
     * re-parsed.
     */
    public function commitStream(): void
    {
        if (null === $this->streamMarkdown || null === $this->streamWidget) {
            return;
        }

        $this->blocks[] = new TranscriptBlock(BlockRole::Assistant, $this->streamMarkdown->getText(), $this->streamWidget);
        $this->streamMarkdown = null;
        $this->streamWidget = null;
    }

    public function clearStream(): void
    {
        if (null !== $this->streamWidget) {
            $this->container->remove($this->streamWidget);
        }

        $this->streamMarkdown = null;
        $this->streamWidget = null;
    }

    public function hasStream(): bool
    {
        return null !== $this->streamMarkdown;
    }

    public function clear(bool $keepWelcome): void
    {
        $this->container->clear();
        $this->blocks = [];
        $this->tools = [];
        $this->subtasks = [];
        $this->streamMarkdown = null;
        $this->streamWidget = null;

        if ($keepWelcome) {
            $this->container->add($this->welcome->widget());
        }
    }

    /**
     * @return list<TranscriptBlock>
     */
    public function blocks(): array
    {
        return $this->blocks;
    }

    private function append(BlockRole $role, string $text): void
    {
        $widget = $this->build($role, $text);
        $this->place($widget);

        $this->blocks[] = new TranscriptBlock($role, $text, $widget);
    }

    /**
     * The in-flight answer stays last: a block added mid-stream (an approval note, a tool call) goes
     * above it.
     */
    private function place(AbstractWidget $widget): void
    {
        $stream = $this->streamWidget;

        if (null !== $stream) {
            $this->container->remove($stream);
        }
        $this->container->add($widget);
        if (null !== $stream) {
            $this->container->add($stream);
        }
    }

    private function build(BlockRole $role, string $text): ContainerWidget
    {
        if (BlockRole::Error === $role) {
            // a plain TextWidget, not Markdown — the color must land on the text itself, and
            // Markdown would apply its own inline styling over it
            $line = new TextWidget(TerminalText::sanitize($text));
            $line->setStyle((new Style())->withColor(ChatLayout::ERROR_COLOR));

            return (new ContainerWidget())->add($line);
        }

        if (BlockRole::User === $role) {
            // shown as typed: Markdown would eat the `*` of `*.php`, the underscores of `__init__` or a `<div>`
            return (new ContainerWidget())
                ->add(new TextWidget(TerminalText::sanitize($text)))
                ->setStyle((new Style())->withBackground(self::USER_MESSAGE_BACKGROUND)->withPadding([0, 1]));
        }

        return (new ContainerWidget())->add(new MarkdownWidget(TerminalText::sanitize($text)));
    }
}
