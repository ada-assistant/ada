<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\SettingsPanelWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SettingItem;

final class SettingsPanelWidgetTest extends TestCase
{
    private Tui $tui;
    private SettingsPanelWidget $panel;
    private VirtualTerminal $terminal;

    /** @var list<array{0: string, 1: string}> */
    private array $changes = [];
    private bool $cancelled = false;

    public function testSetItemsKeepsTheSelectionInBounds(): void
    {
        $this->screen($this->items());
        $this->tui->handleInput("\x1b[B");

        $this->panel->setItems([new SettingItem(id: 'only', label: 'Only', currentValue: 'on', values: ['on', 'off'])]);
        $this->tui->handleInput(' ');

        self::assertSame([['only', 'off']], $this->changes);
    }

    public function testRendersEveryLabelAndValue(): void
    {
        $this->screen($this->items());

        $output = $this->render();

        self::assertStringContainsString('First', $output);
        self::assertStringContainsString('on', $output);
        self::assertStringContainsString('Second', $output);
        self::assertStringContainsString('off', $output);
    }

    public function testTheDescriptionAppearsOnlyOnTheSelectedRow(): void
    {
        $this->screen($this->items());

        $output = $this->render();

        // "First" is selected by default; its description sits on the same line, right after
        // its own label — not a separate row that could be mistaken for another setting
        self::assertStringContainsString('First Describes first', $output);
        self::assertStringNotContainsString('Describes second', $output);
    }

    /**
     * Regression test: a first version of this widget let a long description push the value
     * clean off the row on a narrow terminal — the very thing a settings list exists to show.
     */
    public function testTheValueNeverDisappearsBehindALongDescription(): void
    {
        $items = [
            new SettingItem(
                id: 'long',
                label: 'A reasonably long label',
                currentValue: 'on',
                description: 'A description long enough to fill an entire narrow terminal row on its own.',
                values: ['on', 'off'],
            ),
        ];

        $this->screen($items, columns: 40);

        self::assertStringContainsString('on', $this->render());
    }

    public function testSpaceCyclesTheSelectedValueAndWrapsAround(): void
    {
        $this->screen($this->items());

        $this->tui->handleInput(' ');
        $this->tui->handleInput(' ');
        $this->tui->handleInput(' ');

        self::assertSame([['first', 'maybe'], ['first', 'off'], ['first', 'on']], $this->changes);
    }

    public function testRightAndLeftArrowsAlsoCycleTheValue(): void
    {
        $this->screen($this->items());

        $this->tui->handleInput("\x1b[C"); // right
        $this->tui->handleInput("\x1b[D"); // left

        self::assertSame([['first', 'maybe'], ['first', 'on']], $this->changes);
    }

    public function testDownAndUpMoveTheSelectionAndClampAtBothEnds(): void
    {
        $this->screen($this->items());

        $this->tui->handleInput("\x1b[B"); // down, onto "Second"
        $this->tui->handleInput("\x1b[B"); // down again — clamps, only two items
        self::assertStringContainsString('Second Describes second', $this->render());

        $this->tui->handleInput("\x1b[A"); // up, back onto "First"
        $this->tui->handleInput("\x1b[A"); // up again — clamps at the top
        self::assertStringContainsString('First Describes first', $this->render());
    }

    public function testEscapeInvokesTheCancelCallback(): void
    {
        $this->screen($this->items());

        self::assertFalse($this->cancelled);
        $this->tui->handleInput("\x1b");
        self::assertTrue($this->cancelled);
    }

    /**
     * @return list<SettingItem>
     */
    private function items(): array
    {
        return [
            new SettingItem(id: 'first', label: 'First', currentValue: 'on', description: 'Describes first', values: ['on', 'maybe', 'off']),
            new SettingItem(id: 'second', label: 'Second', currentValue: 'off', description: 'Describes second', values: ['on', 'off']),
        ];
    }

    /**
     * @param list<SettingItem> $items
     */
    private function screen(array $items, int $columns = 80): void
    {
        $this->terminal = new VirtualTerminal($columns, 20);
        $this->tui = new Tui(terminal: $this->terminal);
        $this->changes = [];
        $this->cancelled = false;

        $this->panel = $panel = new SettingsPanelWidget($items, maxVisible: 10);
        $panel->onChange(function (string $id, string $value): void {
            $this->changes[] = [$id, $value];
        });
        $panel->onCancel(function (): void {
            $this->cancelled = true;
        });

        $this->tui->add($panel);
        $this->tui->setFocus($panel);
        $this->tui->start();
    }

    private function render(): string
    {
        $this->tui->requestRender(force: true);
        $this->tui->processRender();

        $stripped = preg_replace('/\x1b(\[[0-9;?]*[ -\/]*[@-~]|[\]_][^\x07]*\x07)/', '', $this->terminal->consumeOutput()) ?? '';

        return preg_replace('/\s+/', ' ', $stripped) ?? $stripped;
    }
}
