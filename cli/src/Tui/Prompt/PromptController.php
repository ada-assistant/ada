<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\StatusBar;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;

/**
 * Owns the prompt widgets and the focus: one prompt at a time, the others wait in a queue. This is the
 * only place that moves the focus to the prompt and gives it back to the input — a turn_complete that
 * arrives while an approval is still unanswered must not steal the focus, or every keystroke aimed at
 * the prompt would be silently lost.
 */
final class PromptController
{
    private ?PromptInterface $active = null;

    /** @var list<PromptInterface> */
    private array $queue = [];

    /**
     * @param \Closure(string $title, string $body): void                       $notify      asks the terminal to notify the user
     * @param \Closure(string $placeholder, \Closure(string): void $then): void $captureLine routes the next submitted line to $then
     * @param \Closure(): void                                                  $onOpen      a prompt is about to be shown
     * @param \Closure(): void                                                  $onClose     a prompt was answered or removed
     */
    public function __construct(
        private readonly ChatLayout $layout,
        private readonly StatusBar $statusBar,
        private readonly KeyParser $parser,
        private readonly \Closure $notify,
        private readonly \Closure $captureLine,
        private readonly \Closure $onOpen,
        private readonly \Closure $onClose,
    ) {
        $this->layout->promptChoices->onSelect($this->onSelect(...));
        $this->layout->promptChoices->onInput($this->onInput(...));
    }

    public function isActive(): bool
    {
        return null !== $this->active;
    }

    /**
     * What the open prompt keeps the turn waiting for; null for one the user opened themselves.
     */
    public function blockedOn(): ?ProgramBlockKind
    {
        return $this->active?->notification()['kind'] ?? null;
    }

    public function enqueue(PromptInterface $prompt): void
    {
        $this->queue[] = $prompt;
        $this->showNextIfIdle();
    }

    /**
     * A prompt that cuts in line, shown at once (the tier picker).
     */
    public function open(PromptInterface $prompt): void
    {
        $this->show($prompt);
    }

    /**
     * The server withdrew an approval (answered elsewhere, or the turn ended): drop it, shown or not.
     */
    public function removeApproval(int $approvalId): void
    {
        if ($this->active instanceof ApprovalPrompt && $this->active->approvalId() === $approvalId) {
            $this->closeActive();

            return;
        }

        $this->queue = array_values(array_filter(
            $this->queue,
            static fn (PromptInterface $prompt): bool => !$prompt instanceof ApprovalPrompt || $prompt->approvalId() !== $approvalId,
        ));
    }

    /**
     * Escape: closes a picker or a question, leaves an approval standing.
     */
    public function cancelCurrentIfCancellable(): bool
    {
        if (null === $this->active || !$this->active->isCancellable()) {
            return false;
        }

        $prompt = $this->active;
        $this->closeActive();
        if ($prompt instanceof ReactsToCancel) {
            $prompt->onCancel();
        }

        return true;
    }

    /**
     * Abandons whatever is shown or queued; the caller decides where the focus goes next.
     */
    public function cancelAll(): void
    {
        $this->queue = [];
        $this->active = null;
        $this->clearWidgets();
    }

    private function showNextIfIdle(): void
    {
        if (null !== $this->active || [] === $this->queue) {
            return;
        }

        $this->show(array_shift($this->queue));
    }

    private function show(PromptInterface $prompt): void
    {
        $this->active = $prompt;
        ($this->onOpen)();

        $status = $prompt->status();
        if (null !== $status) {
            $this->statusBar->flash($status);
        }

        $this->render($prompt);

        $notification = $prompt->notification();
        if (null !== $notification) {
            ($this->notify)($notification['title'], $notification['body']);
        }

        $this->layout->focusPrompt();
    }

    private function render(PromptInterface $prompt): void
    {
        $tabBar = $prompt->tabBar();
        $this->layout->tabBar->setText($tabBar ?? '');
        $this->layout->tabBar->setStyle(null === $tabBar ? (new Style())->withHidden() : null);
        $this->layout->promptHeader->setText($prompt->header());
        $this->layout->promptHeader->setStyle($prompt->headerStyle());
        $this->layout->promptChoices->setItems($prompt->items());

        $selected = $prompt->selectedIndex();
        if (null !== $selected) {
            $this->layout->promptChoices->setSelectedIndex($selected);
        }

        $this->layout->showPrompt(true);
    }

    private function onSelect(SelectEvent $event): void
    {
        $prompt = $this->active;
        if (null === $prompt) {
            return;
        }

        $this->apply($prompt, $prompt->onSelect($event->getValue(), $event->getLabel()));
    }

    private function onInput(string $data): bool
    {
        if (null === $this->active || !$this->active->onKey($data, $this->parser)) {
            return false;
        }

        $this->render($this->active);

        return true;
    }

    private function apply(PromptInterface $prompt, PromptStep $step): void
    {
        // answering may have cancelled everything (a revoked session while the decision was sent)
        if ($this->active !== $prompt) {
            return;
        }

        if ($step->finished) {
            $this->closeActive();
        } elseif (null !== $step->freeTextPlaceholder) {
            ($this->captureLine)($step->freeTextPlaceholder, fn (string $text) => $this->apply($prompt, $prompt->onFreeText($text)));
        } else {
            $this->render($prompt);
            // a free-text answer took the focus to the input: the next question needs it back
            $this->layout->focusPrompt();
        }
    }

    private function closeActive(): void
    {
        $this->active = null;
        $this->clearWidgets();
        $this->statusBar->refresh();
        ($this->onClose)();

        $this->showNextIfIdle();
        if (null === $this->active) {
            $this->layout->focusInput();
        }
    }

    private function clearWidgets(): void
    {
        $this->layout->tabBar->setText('');
        $this->layout->tabBar->setStyle((new Style())->withHidden());
        $this->layout->promptHeader->setText('');
        $this->layout->promptHeader->setStyle(null);
        $this->layout->promptChoices->setItems([]);
        $this->layout->showPrompt(false);
    }
}
