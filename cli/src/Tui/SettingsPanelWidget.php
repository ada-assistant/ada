<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\SettingItem;

/**
 * A settings list — ↑↓ to move, Space/Enter/←→ to cycle a value, Esc to cancel — written from
 * scratch rather than reusing the vendor Symfony\Component\Tui\Widget\SettingsListWidget it
 * replaces: that widget keeps its $items/$selectedIndex private with no accessor, so a subclass
 * can never know which row is highlighted and can't change how a row is laid out. The one thing
 * this class exists to do differently: the selected row's description renders right after its
 * label, on the same line, instead of on its own line below — which read as an unrelated extra
 * setting rather than a note about the row above it.
 *
 * Styling is applied directly with Style::apply() (see ChatScreen::buildTabBar() for the same
 * idiom already used in this codebase) rather than through the vendor stylesheet's element
 * resolution, which is keyed to SettingsListWidget::class specifically and would never match a
 * different widget class.
 */
final class SettingsPanelWidget extends AbstractWidget implements FocusableInterface
{
    use FocusableTrait;
    use KeybindingsTrait;

    private int $selectedIndex = 0;

    /** @var (callable(string, string): void)|null */
    private $onChangeCallback;

    /** @var (callable(): void)|null */
    private $onCancelCallback;

    /**
     * @param list<SettingItem> $items
     */
    public function __construct(
        private array $items,
        private readonly int $maxVisible = 10,
    ) {
    }

    /**
     * @param list<SettingItem> $items
     */
    public function setItems(array $items): void
    {
        $this->items = $items;
        $this->selectedIndex = max(0, min($this->selectedIndex, \count($items) - 1));
        $this->invalidate();
    }

    /**
     * @param callable(string $id, string $value): void $callback
     *
     * @return $this
     */
    public function onChange(callable $callback): static
    {
        $this->onChangeCallback = $callback;

        return $this;
    }

    /**
     * @param callable(): void $callback
     *
     * @return $this
     */
    public function onCancel(callable $callback): static
    {
        $this->onCancelCallback = $callback;

        return $this;
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }

        if ([] === $this->items) {
            return;
        }

        $kb = $this->getKeybindings();

        if ($kb->matches($data, 'select_up')) {
            $this->moveSelection(-1);

            return;
        }

        if ($kb->matches($data, 'select_down')) {
            $this->moveSelection(1);

            return;
        }

        if ($kb->matches($data, 'select_page_up')) {
            $this->moveSelection(-$this->maxVisible);

            return;
        }

        if ($kb->matches($data, 'select_page_down')) {
            $this->moveSelection($this->maxVisible);

            return;
        }

        if ($kb->matches($data, 'select_confirm') || ' ' === $data || $kb->matches($data, 'cursor_right')) {
            $this->cycleValue(1);

            return;
        }

        if ($kb->matches($data, 'cursor_left')) {
            $this->cycleValue(-1);

            return;
        }

        if ($kb->matches($data, 'select_cancel') && null !== $this->onCancelCallback) {
            ($this->onCancelCallback)();
        }
    }

    /**
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        $columns = $context->getColumns();
        $count = \count($this->items);

        $startIndex = max(0, min($this->selectedIndex - (int) floor($this->maxVisible / 2), $count - $this->maxVisible));
        $endIndex = min($startIndex + $this->maxVisible, $count);

        $lines = [];
        for ($i = $startIndex; $i < $endIndex; ++$i) {
            $lines[] = $this->renderItem($this->items[$i], $i === $this->selectedIndex, $columns);
        }

        $hint = (new Style())->withColor('gray')->apply('  ↑↓ Navigate  Space/Enter Activate  Esc Cancel');
        $lines[] = AnsiUtils::truncateToWidth($hint, $columns);

        return $lines;
    }

    private function moveSelection(int $delta): void
    {
        $next = max(0, min(\count($this->items) - 1, $this->selectedIndex + $delta));
        if ($next !== $this->selectedIndex) {
            $this->selectedIndex = $next;
            $this->invalidate();
        }
    }

    private function cycleValue(int $direction): void
    {
        $item = $this->items[$this->selectedIndex];
        if (!$item->hasValues()) {
            return;
        }

        $values = $item->getValues();
        $count = \count($values);
        $currentIndex = array_search($item->getCurrentValue(), $values, true);
        // a value not among the offered ones has no position to step from — read the miss as
        // stepping onto the list itself, from whichever end $direction points at
        $nextIndex = false === $currentIndex ? ($direction > 0 ? 0 : $count - 1) : ($currentIndex + $direction + $count) % $count;
        $newValue = $values[$nextIndex];

        $item->setCurrentValue($newValue);
        $this->invalidate();

        if (null !== $this->onChangeCallback) {
            ($this->onChangeCallback)($item->getId(), $newValue);
        }
    }

    /**
     * The value column must stay visible no matter how long a description is — the whole point
     * of the row is to show what the setting is currently set to. So the description is truncated
     * to whatever room is left between the label and the value (see minSuffixBudget below), and
     * dropped entirely rather than shown as a bare ellipsis once there isn't enough of it left to
     * be worth reading.
     */
    private function renderItem(SettingItem $item, bool $isSelected, int $columns): string
    {
        $cursor = $isSelected ? '→ ' : '  ';
        $label = $isSelected ? (new Style())->withBold()->apply($item->getLabel()) : $item->getLabel();
        $value = (new Style())->withColor($isSelected ? 'cyan' : 'gray')->apply($item->getCurrentValue());

        $leftWidth = AnsiUtils::visibleWidth($cursor.$label);
        $valueWidth = AnsiUtils::visibleWidth($value);

        $suffix = '';
        $description = $isSelected ? $item->getDescription() : null;
        if (null !== $description && '' !== $description) {
            // reserve the "  " lead-in (2) and at least one column of spacing before the value (1)
            $descriptionBudget = $columns - $leftWidth - $valueWidth - 3;
            $minSuffixBudget = 10;
            if ($descriptionBudget >= $minSuffixBudget) {
                $suffix = '  '.(new Style())->withColor('gray')->apply(AnsiUtils::truncateToWidth($description, $descriptionBudget));
            }
        }

        $leftWidth = AnsiUtils::visibleWidth($cursor.$label.$suffix);
        $spacing = max(1, $columns - $leftWidth - $valueWidth - 2);

        $line = $cursor.$label.$suffix.str_repeat(' ', $spacing).$value;

        return AnsiUtils::truncateToWidth($line, $columns);
    }

    /**
     * @return array<string, string[]>
     */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'select_up' => [Key::UP],
            'select_down' => [Key::DOWN],
            'select_page_up' => [Key::PAGE_UP],
            'select_page_down' => [Key::PAGE_DOWN],
            'select_confirm' => [Key::ENTER],
            'select_cancel' => [Key::ESCAPE, 'ctrl+c'],
            'cursor_left' => [Key::LEFT, 'ctrl+b'],
            'cursor_right' => [Key::RIGHT, 'ctrl+f'],
        ];
    }
}
