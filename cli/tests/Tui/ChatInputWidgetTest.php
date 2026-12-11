<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\ChatInputWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;

final class ChatInputWidgetTest extends TestCase
{
    public function testShowsThePlaceholderWhenEmpty(): void
    {
        [$tui, $terminal] = $this->screen('Type a message…');

        $output = $this->render($tui, $terminal);

        self::assertStringContainsString('Type a message…', $output);
    }

    public function testHidesThePlaceholderOnceTextIsTyped(): void
    {
        [$tui, $terminal, $input] = $this->screen('Type a message…');

        $tui->handleInput('h');
        $output = $this->render($tui, $terminal);

        self::assertStringNotContainsString('Type a message…', $output);
        self::assertSame('h', $input->getText());
    }

    public function testThePlaceholderNeverLeaksIntoTheBuffer(): void
    {
        [, , $input] = $this->screen('Type a message…');

        self::assertSame('', $input->getText());
    }

    /**
     * The cursor marker is a zero-width APC sequence ScreenWriter later extracts to place the
     * hardware cursor — stripping ANSI codes to measure the placeholder's position must not
     * strip the marker along with them, or the terminal cursor goes missing whenever the
     * placeholder is showing.
     */
    public function testKeepsTheCursorMarkerWhenThePlaceholderIsShown(): void
    {
        $input = new ChatInputWidget();
        $input->setPlaceholder('Type a message…');
        $input->setFocused(true);

        $lines = $input->render(new RenderContext(40, 3));

        self::assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, $lines[0]);
    }

    public function testDropsItsOwnFrameRowsSoTheOuterBorderDoesNotDouble(): void
    {
        [$tui, $terminal] = $this->screen('');

        $output = $this->render($tui, $terminal);

        // EditorRenderer's own top/bottom hairline is a bare `─` row with no corners — only the
        // outer rounded border's corners should be present, not a second straight-line frame.
        self::assertSame(1, substr_count($output, '╭'));
        self::assertSame(1, substr_count($output, '╰'));
    }

    /**
     * @return array{0: Tui, 1: VirtualTerminal, 2: ChatInputWidget}
     */
    private function screen(string $placeholder): array
    {
        $terminal = new VirtualTerminal(60, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new ChatInputWidget();
        $input->setPlaceholder($placeholder);
        $input->setMinVisibleLines(1);
        $input->setMaxVisibleLines(6);

        $frame = (new ContainerWidget())->add($input);
        $frame->setStyle((new Style())->withBorder([1], BorderPattern::ROUNDED, color: 'bright_black')->withPadding([0, 1]));

        $tui->add($frame);
        $tui->setFocus($input);
        $tui->start();

        return [$tui, $terminal, $input];
    }

    private function render(Tui $tui, VirtualTerminal $terminal): string
    {
        $tui->requestRender(force: true);
        $tui->processRender();

        $stripped = preg_replace('/\x1b(\[[0-9;?]*[ -\/]*[@-~]|[\]_][^\x07]*\x07)/', '', $terminal->consumeOutput()) ?? '';

        return preg_replace('/\s+/', ' ', $stripped) ?? $stripped;
    }
}
