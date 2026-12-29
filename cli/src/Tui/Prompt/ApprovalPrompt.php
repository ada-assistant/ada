<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Prompt;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Policy\PermissionRule;
use Ada\Cli\Tui\ApprovalCard;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramBlockKind;

final class ApprovalPrompt implements PromptInterface
{
    private int $page = 0;

    private readonly int $pageCount;

    /**
     * @param \Closure(PendingApproval, ApprovalChoice): void $onDecision
     * @param list<string>|null                               $rememberablePrefix the command words a "don't ask again" would cover, null when none is safe to offer
     */
    public function __construct(
        private readonly PendingApproval $approval,
        private readonly ApprovalCard $card,
        private readonly \Closure $onDecision,
        private readonly ?array $rememberablePrefix = null,
    ) {
        $this->pageCount = $card->pageCount($approval);
    }

    public function approvalId(): int
    {
        return $this->approval->id;
    }

    // rendered exclusively from $approval->arguments — the exact payload the ledger fingerprints and
    // the tool executes — never from $argumentsSummary, a free-text string the server builds only for
    // display and which does not bind to what actually runs. See ApprovalCard's own docblock.
    // No forced color: ApprovalCard's own text must stay provably free of ANSI; the bordered, padded
    // card is what sets this apart.
    public function header(): string
    {
        return $this->card->render($this->approval, $this->page);
    }

    public function headerStyle(): ?Style
    {
        return null;
    }

    public function tabBar(): ?string
    {
        return null;
    }

    public function items(): array
    {
        $items = [['value' => ApprovalChoice::Once->value, 'label' => 'Approve', 'description' => 'Run this tool call once']];

        if (PermissionRule::isFileEdit($this->approval->toolName)) {
            $items[] = ['value' => ApprovalChoice::Session->value, 'label' => 'Approve all file edits', 'description' => 'Until you quit ada'];
        } elseif (PermissionRule::isServerTool($this->approval->toolName)) {
            $items[] = ['value' => ApprovalChoice::Session->value, 'label' => 'Approve all its calls', 'description' => 'This tool, whatever its arguments, until you quit ada'];
        } elseif (PermissionRule::FS_MOVE === $this->approval->toolName && true !== ($this->approval->arguments['overwrite'] ?? false)) {
            $items[] = ['value' => ApprovalChoice::Session->value, 'label' => 'Approve all moves', 'description' => 'Those that overwrite nothing, until you quit ada'];
        } elseif ('shell_run' === $this->approval->toolName && null !== $this->rememberablePrefix) {
            $command = TerminalText::sanitize(implode(' ', $this->rememberablePrefix)).' …';
            $items[] = ['value' => ApprovalChoice::Session->value, 'label' => \sprintf('Approve %s', (new Style())->withUnderline()->apply($command)), 'description' => 'Until you quit ada'];
            $items[] = ['value' => ApprovalChoice::Always->value, 'label' => \sprintf('Approve %s in this project', (new Style())->withUnderline()->apply($command)), 'description' => 'Remembered; revoke it with /permissions'];
        }

        $items[] = ['value' => ApprovalChoice::Deny->value, 'label' => 'Deny', 'description' => 'Reject this tool call'];

        return $items;
    }

    public function selectedIndex(): ?int
    {
        return null;
    }

    public function status(): string
    {
        return 'waiting for your approval — see the prompt below';
    }

    /**
     * @return array{title: string, body: string, kind: ProgramBlockKind}
     */
    public function notification(): array
    {
        return ['kind' => ProgramBlockKind::Permission, 'title' => 'Ada — approval needed', 'body' => \sprintf('%s: %s', $this->approval->toolLabel, $this->approval->argumentsSummary)];
    }

    public function isCancellable(): bool
    {
        return false;
    }

    public function onSelect(string $value, string $label): PromptStep
    {
        $choice = ApprovalChoice::tryFrom($value);
        if (null === $choice) {
            return PromptStep::continue();
        }

        ($this->onDecision)($this->approval, $choice);

        return PromptStep::finished();
    }

    public function onFreeText(string $text): PromptStep
    {
        return PromptStep::continue();
    }

    // Left/Right page a card that spans several screens (a batch of moves); Enter still decides
    public function onKey(string $data, KeyParser $parser): bool
    {
        if ($this->pageCount < 2) {
            return false;
        }

        if ($parser->matches($data, Key::LEFT) && $this->page > 0) {
            --$this->page;

            return true;
        }

        if ($parser->matches($data, Key::RIGHT) && $this->page < $this->pageCount - 1) {
            ++$this->page;

            return true;
        }

        return false;
    }
}
