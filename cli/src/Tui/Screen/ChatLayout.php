<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Screen;

use Ada\Cli\Tui\ChatInputWidget;
use Ada\Cli\Tui\SettingsPanelWidget;
use Ada\Cli\Tui\TodoPanelText;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\SettingItem;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * The widget tree and which panel is visible — no behaviour. Widgets are built once and only ever
 * hidden, never detached: a detached widget loses its place in the focus order.
 */
final class ChatLayout
{
    public const string DANGER_COLOR = '#ff8c00';
    public const string ERROR_COLOR = '#e5484d';
    public const string DEFAULT_PLACEHOLDER = 'Type a message and press Enter. Type / for a list of commands.';

    public readonly ContainerWidget $transcriptContainer;
    public readonly TextWidget $statusLine;
    public readonly ChatInputWidget $input;
    public readonly TextWidget $tabBar;
    public readonly TextWidget $promptHeader;
    public readonly SelectListWidget $promptChoices;
    public readonly SelectListWidget $completionChoices;
    public readonly TextWidget $settingsNotice;
    public readonly SettingsPanelWidget $settingsList;

    private readonly ContainerWidget $chatView;
    private readonly TextWidget $bannerLine;
    private readonly TextWidget $todoPanel;
    private readonly TextWidget $attachmentsLine;
    private readonly TextWidget $authNotice;
    private readonly ContainerWidget $promptContainer;
    private readonly ContainerWidget $completionContainer;
    private readonly ContainerWidget $settingsContainer;

    /**
     * @param list<SettingItem> $settingItems
     */
    public function __construct(private readonly Tui $tui, array $settingItems, int $inputMaxLines)
    {
        $this->transcriptContainer = (new ContainerWidget())
            ->expandVertically(true)
            ->setStyle((new Style())->withGap(1));

        $this->bannerLine = new TextWidget('');
        $this->bannerLine->setStyle((new Style())->withHidden());

        $this->todoPanel = new TextWidget('');
        $this->todoPanel->setStyle((new Style())->withHidden());

        $this->attachmentsLine = new TextWidget('');
        $this->attachmentsLine->setStyle((new Style())->withHidden());

        $this->authNotice = new TextWidget('');
        $this->authNotice->setStyle((new Style())->withHidden());

        $this->statusLine = new TextWidget('');

        $this->tabBar = new TextWidget('');
        $this->tabBar->setStyle((new Style())->withHidden());
        $this->promptHeader = new TextWidget('');
        $this->promptChoices = new SelectListWidget(items: []);
        $this->promptContainer = (new ContainerWidget())
            ->add($this->tabBar)
            ->add($this->promptHeader)
            ->add($this->promptChoices);
        $this->showPrompt(false);

        $this->completionChoices = new SelectListWidget(items: [], maxVisible: 4);
        $this->completionContainer = (new ContainerWidget())->add($this->completionChoices);
        $this->showCompletion(false);

        $this->input = new ChatInputWidget();
        $this->input->setPlaceholder(self::DEFAULT_PLACEHOLDER);
        $this->input->setMinVisibleLines(1);
        $this->input->setMaxVisibleLines($inputMaxLines);

        $inputFrame = (new ContainerWidget())->add($this->input);
        $inputFrame->setStyle(
            (new Style())->withBorder([1], BorderPattern::ROUNDED, color: 'bright_black')->withPadding([0, 1]),
        );

        // Zero gap: the auth notice and the status line read as belonging to the input, not as
        // separate sections of their own — a blank line on both sides of the box read as a gap
        // in the layout rather than as breathing room.
        $inputArea = (new ContainerWidget())
            ->setStyle((new Style())->withGap(0))
            ->add($this->authNotice)
            ->add($this->completionContainer)
            ->add($this->attachmentsLine)
            ->add($inputFrame)
            ->add($this->statusLine);

        $this->chatView = (new ContainerWidget())
            ->expandVertically(true)
            ->setStyle((new Style())->withGap(1))
            ->add($this->bannerLine)
            ->add($this->transcriptContainer)
            ->add($this->todoPanel)
            ->add($this->promptContainer)
            ->add($inputArea);

        $settingsHeader = new TextWidget('Settings');
        $settingsHeader->setStyle((new Style())->withBold());

        $this->settingsNotice = new TextWidget('');
        $this->settingsNotice->setStyle((new Style())->withHidden());

        $this->settingsList = new SettingsPanelWidget(items: $settingItems, maxVisible: 12);

        $this->settingsContainer = (new ContainerWidget())
            ->add($settingsHeader)
            ->add($this->settingsNotice)
            ->add($this->settingsList);
        $this->setSettingsVisible(false);

        // gap 0: chatView and settingsContainer are never both visible, so there is never a gap
        // between them to size — each side carries its own internal gap instead.
        $rootStack = (new ContainerWidget())
            ->expandVertically(true)
            ->setStyle((new Style())->withGap(0))
            ->add($this->chatView)
            ->add($this->settingsContainer);

        $this->tui->add($rootStack);
        $this->tui->setFocus($this->input);
    }

    public function showPrompt(bool $visible): void
    {
        $this->promptContainer->setStyle($visible
            ? (new Style())->withBorder([1], color: 'bright_black')->withPadding([1, 2])->withGap(1)
            : (new Style())->withHidden());
    }

    public function showCompletion(bool $visible): void
    {
        $this->completionContainer->setStyle($visible ? null : (new Style())->withHidden());
    }

    /**
     * The settings panel takes over the whole screen, transcript included.
     */
    public function showSettings(bool $visible): void
    {
        $this->setSettingsVisible($visible);
        $this->chatView->setStyle($visible ? (new Style())->withHidden() : (new Style())->withGap(1));
    }

    public function setSettingsNotice(?string $text): void
    {
        $this->settingsNotice->setText($text ?? '');
        $this->settingsNotice->setStyle(null === $text ? (new Style())->withHidden() : (new Style())->withColor(self::ERROR_COLOR));
    }

    /**
     * @param list<array{content: string, status: 'pending'|'in_progress'|'done'}> $tasks
     */
    public function setTodos(array $tasks): void
    {
        $text = TodoPanelText::render($tasks);
        $this->todoPanel->setText($text);
        $this->todoPanel->setStyle('' === $text ? (new Style())->withHidden() : new Style());
    }

    /**
     * The files waiting for the next message, one line above the input; hidden when there are none.
     *
     * @param list<string> $names already sanitized
     */
    public function setAttachments(array $names): void
    {
        if ([] === $names) {
            $this->attachmentsLine->setText('');
            $this->attachmentsLine->setStyle((new Style())->withHidden());

            return;
        }

        $this->attachmentsLine->setText(\sprintf('📎 %d %s: %s', \count($names), 1 === \count($names) ? 'file attached' : 'files attached', implode(', ', $names)));
        $this->attachmentsLine->setStyle(new Style());
    }

    public function setPublicTierWarning(bool $visible, bool $toolsBlocked = true): void
    {
        if ($visible) {
            // with the setting off the tools do run: the warning is then about where what they read goes
            $this->bannerLine->setText($toolsBlocked
                ? '⚠ Local tools are disabled: the selected tier is not private.'
                : '⚠ The selected tier is not private: what the local tools read is sent to it.');
            $this->bannerLine->setStyle((new Style())->withColor(self::DANGER_COLOR));
        } else {
            $this->bannerLine->setText('');
            $this->bannerLine->setStyle((new Style())->withHidden());
        }
    }

    public function setDisconnectedNotice(bool $visible): void
    {
        if ($visible) {
            $this->authNotice->setText('✗ Not connected · Type /login to connect this device');
            $this->authNotice->setStyle((new Style())->withColor(self::ERROR_COLOR));
        } else {
            $this->authNotice->setText('');
            $this->authNotice->setStyle((new Style())->withHidden());
        }
    }

    public function setInputMaxLines(int $lines): void
    {
        $this->input->setMaxVisibleLines($lines);
    }

    public function focusInput(): void
    {
        $this->tui->setFocus($this->input);
    }

    public function focusPrompt(): void
    {
        $this->tui->setFocus($this->promptChoices);
    }

    public function focusSettings(): void
    {
        $this->tui->setFocus($this->settingsList);
    }

    private function setSettingsVisible(bool $visible): void
    {
        $this->settingsContainer->setStyle($visible
            ? (new Style())->withPadding([1, 2])->withGap(1)
            : (new Style())->withHidden());
    }
}
