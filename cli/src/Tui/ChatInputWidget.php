<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\EditorWidget;

/**
 * The chat input: EditorWidget wrapped in a bordered ContainerWidget by ChatScreen, with two
 * behaviours the vendor widget doesn't offer.
 *
 * EditorRenderer always emits its own top/bottom `─` frame rows — redundant, and visually a
 * double frame, once wrapped in a bordered container. They're dropped here; the cursor marker
 * never lands on those two rows, so ScreenWriter still places the hardware cursor correctly.
 * Content that overflows setMaxVisibleLines() would normally carry a `↑ N more`/`↓ N more`
 * indicator on the row being dropped — accepted: a chat message rarely exceeds a handful of
 * visible lines, and losing the indicator only means silent scrolling instead of a labelled one.
 *
 * The placeholder is a pure display artefact recomputed every frame from the still-empty buffer —
 * it never enters getText(), so it can never leak into a submitted message.
 */
final class ChatInputWidget extends EditorWidget
{
    private string $placeholder = '';

    public function setPlaceholder(string $placeholder): static
    {
        if ($placeholder !== $this->placeholder) {
            $this->placeholder = $placeholder;
            // drawn only while the editor is empty, which the editor itself does not watch
            $this->invalidate();
        }

        return $this;
    }

    /**
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        $lines = \array_slice(parent::render($context), 1, -1);

        if ('' !== $this->placeholder && '' === $this->getText() && [] !== $lines) {
            $lines[0] = $this->overlayPlaceholder($lines[0], $context->getColumns());
        }

        return $lines;
    }

    /**
     * Splices the placeholder in right after the cursor marker rather than stripping and
     * rebuilding the line: the marker is a zero-width APC sequence (`\x1b_pi:c;…\x07`)
     * ScreenWriter later extracts to place the hardware cursor, and stripAnsiCodes() would
     * discard it along with the color codes — losing cursor placement whenever the
     * placeholder is shown. Falls back to the stripped line when unfocused (no marker at all).
     */
    private function overlayPlaceholder(string $line, int $columns): string
    {
        $markerEnd = $this->cursorMarkerEnd($line);
        $prefix = null !== $markerEnd ? substr($line, 0, $markerEnd) : rtrim(AnsiUtils::stripAnsiCodes($line));
        $used = AnsiUtils::visibleWidth($prefix);
        $hint = AnsiUtils::truncateToWidth($this->placeholder, max(0, $columns - $used), '');
        $padding = max(0, $columns - $used - AnsiUtils::visibleWidth($hint));

        return $prefix."\x1b[2m".$hint."\x1b[22m".str_repeat(' ', $padding);
    }

    private function cursorMarkerEnd(string $line): ?int
    {
        $start = strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX);
        if (false === $start) {
            return null;
        }

        $terminator = strpos($line, "\x07", $start);

        return false !== $terminator ? $terminator + 1 : null;
    }
}
