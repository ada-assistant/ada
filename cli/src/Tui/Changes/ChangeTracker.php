<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Changes;

use Ada\Cli\Mcp\ToolCallReport;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Session\ToolRuntime;
use Ada\Cli\Support\Git;
use Ada\Cli\Support\GitDiff;
use Ada\Cli\Tui\Completion\Completion;
use Ada\Cli\Tui\Prompt\PickerPrompt;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * What ada's write tools changed: the per-turn recap, and the `/undo` and `/diff` commands that act
 * on it.
 */
final class ChangeTracker
{
    private const int RECAP_FILES = 6;

    /** @var array<string, array{added: int, removed: int}> files written since the last recap, by path */
    private array $turnChanges = [];

    /** told to the model at the start of the next message once the user reverted some of its edits */
    private ?string $pendingUndoNote = null;

    /** @var array<string, true> every path a write tool changed during this session */
    private array $sessionTouched = [];

    /**
     * @param \Closure(): bool                       $isBusy    a turn, a prompt or a login is in progress
     * @param (\Closure(list<string>): ?string)|null $gitRunner
     */
    public function __construct(
        private readonly ToolRuntime $runtime,
        private readonly Transcript $transcript,
        private readonly PromptController $prompts,
        private readonly Completion $completion,
        private readonly \Closure $isBusy,
        private readonly ?\Closure $gitRunner = null,
    ) {
    }

    public function record(ToolCallReport $report): void
    {
        foreach ($report->files as $file) {
            $this->sessionTouched[$file] = true;
            $this->turnChanges[$file] ??= ['added' => 0, 'removed' => 0];
        }

        if (null !== $report->changes && 1 === \count($report->files)) {
            $this->turnChanges[$report->files[0]]['added'] += $report->changes['added'];
            $this->turnChanges[$report->files[0]]['removed'] += $report->changes['removed'];
        }
    }

    /**
     * A new turn starts: what was written before is no longer worth a recap. Returns the note about the
     * user's reverts the model has not heard yet.
     */
    public function startTurn(): ?string
    {
        $this->turnChanges = [];
        $note = $this->pendingUndoNote;
        $this->pendingUndoNote = null;

        return $note;
    }

    public function forgetConversation(): void
    {
        $this->turnChanges = [];
        $this->pendingUndoNote = null;
    }

    public function recap(): void
    {
        if ([] === $this->turnChanges) {
            return;
        }

        $files = array_keys($this->turnChanges);
        $added = array_sum(array_column($this->turnChanges, 'added'));
        $removed = array_sum(array_column($this->turnChanges, 'removed'));
        $this->turnChanges = [];

        $shown = array_map(static fn (string $file): string => '`'.TerminalText::sanitize($file).'`', \array_slice($files, 0, self::RECAP_FILES));
        $more = \count($files) > self::RECAP_FILES ? \sprintf(' and %d more', \count($files) - self::RECAP_FILES) : '';

        $this->transcript->addSystem(\sprintf(
            '_Changed %d %s%s: %s%s_',
            \count($files),
            1 === \count($files) ? 'file' : 'files',
            $added + $removed > 0 ? \sprintf(' (+%d −%d)', $added, $removed) : '',
            implode(', ', $shown),
            $more,
        ));
    }

    /**
     * `/undo`: puts back what ada's write tools changed since the last message, after a confirmation
     * (the bytes come from memory, there is no approval card). Refused while a turn or a prompt is
     * in progress: it would race the model's next write.
     */
    public function undo(): void
    {
        if (($this->isBusy)()) {
            $this->transcript->addError('✗ Cannot undo while a prompt or a turn is in progress.');

            return;
        }

        $files = $this->runtime->snapshots->lastGroupFiles();
        if ([] === $files) {
            $this->transcript->addSystem('_Nothing to undo._');

            return;
        }

        $names = array_map(static fn (string $file): string => TerminalText::sanitize($file), $files);
        $shown = implode(', ', \array_slice($names, 0, self::RECAP_FILES)).(\count($names) > self::RECAP_FILES ? \sprintf(' and %d more', \count($names) - self::RECAP_FILES) : '');

        $this->completion->close();
        $this->prompts->open(new PickerPrompt(\sprintf('Revert ada\'s last changes (%s)?', $shown), [
            ['value' => 'revert', 'label' => 'Revert', 'description' => 'put the files back as they were'],
            ['value' => 'cancel', 'label' => 'Cancel'],
        ], function (string $choice): void {
            if ('revert' === $choice) {
                $this->revert();
            }
        }));
    }

    /**
     * `/diff [ada] [--staged]`: git's own view of the changes, through the hardened runner
     * rather than `shell_read` (which needs a sandbox, a conversation and caps the output at 8 000 characters).
     */
    public function diff(string $argument): void
    {
        if (($this->isBusy)()) {
            $this->transcript->addError('✗ Cannot show the diff while a prompt or a turn is in progress: the files are still moving.');

            return;
        }

        $words = '' === $argument ? [] : preg_split('/\s+/', $argument);
        $staged = \in_array('--staged', $words, true);
        $adaOnly = \in_array('ada', $words, true);
        if ([] !== array_diff($words, ['ada', '--staged'])) {
            $this->transcript->addError('✗ Usage: /diff [ada] [--staged]');

            return;
        }

        $run = $this->gitRunner ?? Git::runner($this->runtime->workspace->base, 10.0);
        $markdown = GitDiff::render($this->runtime->pathGuard, $run, $staged, $adaOnly ? array_keys($this->sessionTouched) : null);

        if (null === $markdown) {
            $this->transcript->addError('✗ Cannot read the changes: this is not a git repository, or git is not available.');
        } elseif ('' === $markdown) {
            $this->transcript->addSystem('_No '.($staged ? 'staged ' : '').($adaOnly ? 'changes by ada' : 'changes').'. Untracked files are not part of `git diff`._');
        } else {
            $this->transcript->addSystem($markdown."\n\n_Untracked files are not shown._");
        }
    }

    private function revert(): void
    {
        $report = $this->runtime->snapshots->undoLastGroup($this->runtime->pathGuard);

        $this->runtime->auditLog->record(
            $this->runtime->conversationHandle->uuid() ?? 'none',
            'undo',
            ApprovalLedger::fingerprint(['restored' => $report->restored, 'skipped' => array_column($report->skipped, 0)]),
            AuditDecision::Executed,
            0.0,
            implode(', ', $report->restored),
        );

        $quote = static fn (string $file): string => '`'.TerminalText::sanitize($file).'`';
        if ([] !== $report->restored) {
            $this->transcript->addSystem(\sprintf('_Reverted %d %s: %s_', \count($report->restored), 1 === \count($report->restored) ? 'file' : 'files', implode(', ', array_map($quote, $report->restored))));
            $named = \array_slice($report->restored, 0, 20);
            $more = \count($report->restored) > \count($named) ? \sprintf(' and %d more', \count($report->restored) - \count($named)) : '';
            $this->pendingUndoNote = 'Note: the user reverted your previous edits to '.implode(', ', $named).$more.'; those files are back as they were before.';
        }

        foreach ($report->skipped as [$file, $reason]) {
            $this->transcript->addError(\sprintf('✗ %s not restored: %s', TerminalText::sanitize($file), TerminalText::sanitize($reason)));
        }
    }
}
