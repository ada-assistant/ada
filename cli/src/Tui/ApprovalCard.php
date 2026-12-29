<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

use Ada\Cli\Api\Dto\PendingApproval;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\UnifiedDiff;
use Ada\Cli\Tool\ForgeWrite;
use Ada\Cli\Tool\FsDelete;
use Ada\Cli\Tool\FsEdit;
use Ada\Cli\Tool\FsMove;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\ToolCallException;
use Ada\Cli\Tui\Diff\DiffRenderer;

/**
 * Renders the text shown on the approval card, before a human presses "Approve" — the point
 * the whole feature's security ultimately rests on: the user's attention at the moment of approving. Renders exclusively
 * from `PendingApproval::$arguments`, never from `$argumentsSummary` — the free-text summary the
 * server builds only for display, truncated and formatted server-side, which a compromised server
 * or a manipulated model could make say anything regardless of what will actually run.
 * `$arguments` is the same payload App\Policy\ApprovalLedger fingerprints and
 * App\Mcp\ToolCallHandler executes, so what is rendered here is provably what happens next.
 *
 * `shell_run`, `fs_write` and `fs_edit` get a dedicated rendering — a command line and its resolved
 * working directory, or a resolved path and a diff against the file's current content — because those
 * are exactly the tools whose arguments the user cannot safely approve blind. Every other tool
 * (including a `device_*`/`mcp_*` remote tool, whose shape this class does not know ahead of time)
 * falls back to a generic key/value listing of the whole argument bag.
 *
 * Every value here is server- or model-controlled text, so everything is passed through
 * TerminalText::sanitize() before it reaches the widget.
 */
final readonly class ApprovalCard
{
    private const int MAX_VALUE_LENGTH = 500;

    /**
     * A write to one of these is not just "a file changed" — it plants code (or configuration
     * that runs code) which executes later, unattended, at the next `git commit`, `make`,
     * `composer install`, `npm install`, `direnv allow`, or CI run, with no second approval and no
     * `CommandPolicy` involvement. `.git/hooks/` is on the deny list outright (never reachable
     * here); the rest are ordinary, legitimately writable project files this only adds a warning
     * line for.
     *
     * @var list<string>
     */
    private const array EXECUTION_RELEVANT_SUFFIXES = [
        'Makefile', 'makefile', 'composer.json', 'package.json', '.envrc',
    ];

    /** @var list<string> */
    private const array EXECUTION_RELEVANT_DIRECTORIES = ['.github/workflows/', '.vscode/', 'bin/'];

    private const int MAX_DIFF_CHARS = 8000;

    private const int BATCH_FOLDERS_SHOWN = 8;

    private const int BATCH_PAGE_LINES = 20;

    public function __construct(private PathGuard $pathGuard, private bool $trashAvailable = true, private bool $color = false, private ?BackgroundTasks $tasks = null, private ?Forge $forge = null)
    {
    }

    /**
     * How many screens the card spans: 1 for everything but a batch of moves, which adds one per
     * {@see BATCH_PAGE_LINES} lines of items so that nothing it moves stays out of sight.
     */
    public function pageCount(PendingApproval $approval): int
    {
        if ('fs_delete' === $approval->toolName && isset($approval->arguments['paths'])) {
            $plan = $this->safeDeletePlan($approval->arguments);

            return null === $plan ? 1 : 1 + max(1, (int) ceil(\count($this->deleteItemLines($plan)) / self::BATCH_PAGE_LINES));
        }

        if ('fs_move' !== $approval->toolName || !isset($approval->arguments['moves'])) {
            return 1;
        }

        $plan = $this->safePlan($approval->arguments);

        return null === $plan ? 1 : 1 + max(1, (int) ceil(\count($this->batchItemLines($plan)) / self::BATCH_PAGE_LINES));
    }

    public function render(PendingApproval $approval, int $page = 0): string
    {
        $label = TerminalText::sanitize($approval->toolLabel);
        $name = TerminalText::sanitize($approval->toolName);

        $body = match ($approval->toolName) {
            'shell_run' => $this->renderShellRun($approval->arguments),
            'shell_kill' => $this->renderShellKill($approval->arguments),
            'fs_write' => $this->renderFsWrite($approval->arguments),
            'fs_edit' => $this->renderFsEdit($approval->arguments),
            'fs_move' => $this->renderFsMove($approval->arguments, $page),
            'fs_delete' => $this->renderFsDelete($approval->arguments, $page),
            ForgeWrite::NAME => $this->renderForgeWrite($approval->arguments),
            default => $this->renderArguments($approval->arguments),
        };

        return \sprintf("⚠ Approval required — %s (%s)\n\n%s", $label, $name, $body);
    }

    /**
     * What leaves the machine, in full: the text is shown as it will be published, under the
     * user's own name.
     *
     * @param array<string, mixed> $arguments
     */
    private function renderForgeWrite(array $arguments): string
    {
        $operation = $arguments['operation'] ?? null;
        if (null === $this->forge || !\is_string($operation) || !\in_array($operation, ForgeWrite::OPERATIONS, true)) {
            return $this->renderArguments($arguments);
        }

        // read the way the tool reads it: a number written as a string is still the one acted on
        $id = static fn (mixed $value): ?int => \is_int($value) ? $value : (\is_string($value) && ctype_digit($value) ? (int) $value : null);
        $number = '#'.($id($arguments['number'] ?? null) ?? '?');
        $action = match ($operation) {
            'pr_create' => 'Open a pull request from the current branch'.(true === ($arguments['draft'] ?? false) ? ' (draft)' : ''),
            'pr_update' => 'Edit pull request '.$number.(\is_bool($arguments['draft'] ?? null) ? ($arguments['draft'] ? ' · back to draft' : ' · mark ready for review') : ''),
            'pr_comment' => 'Comment on pull request '.$number,
            'pr_merge' => \sprintf('⚠ Merge pull request %s (%s)', $number, \is_string($arguments['method'] ?? null) ? $arguments['method'] : 'merge'),
            'issue_create' => 'Open an issue',
            'issue_comment' => 'Comment on issue '.$number,
            'ci_rerun' => \sprintf('Rerun CI run %s (%s)', $id($arguments['run_id'] ?? null) ?? '?', false === ($arguments['failed_only'] ?? true) ? 'every job' : 'failed jobs only'),
            'push' => \sprintf('git push the current branch to `%s` (never forced)', $this->forge->remote),
            'fetch' => \sprintf('git fetch from `%s`', $this->forge->remote),
            'pull' => \sprintf('git pull the current branch from `%s` (fast-forward only)', $this->forge->remote),
        };

        $lines = [
            \sprintf('On: %s %s', $this->forge->type->label(), self::clean($this->forge->repository)),
            self::clean($action),
        ];
        foreach (['title' => 'Title', 'base' => 'Into'] as $key => $label) {
            if (\is_string($arguments[$key] ?? null)) {
                $lines[] = \sprintf('%s: %s', $label, self::clean($arguments[$key]));
            }
        }

        if (\is_string($arguments['body'] ?? null) && '' !== $arguments['body']) {
            $body = $arguments['body'];
            $more = mb_strlen($body) - self::MAX_DIFF_CHARS;
            $lines[] = '';
            $lines[] = 'Text, published under your name:';
            $lines[] = TerminalText::sanitize($more > 0 ? mb_substr($body, 0, self::MAX_DIFF_CHARS) : $body);
            if ($more > 0) {
                $lines[] = \sprintf('⚠ … and %d more characters not shown here.', $more);
            }
        }

        if (\in_array($operation, ['push', 'fetch', 'pull'], true)) {
            $lines[] = 'Runs outside the sandbox with your git credentials; the repository\'s hooks do not run.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderShellRun(array $arguments): string
    {
        $command = $arguments['command'] ?? null;
        if (!\is_string($command) || '' === $command) {
            return $this->renderArguments($arguments);
        }

        $cwd = \is_string($arguments['cwd'] ?? null) ? $arguments['cwd'] : '.';
        $resolvedCwd = $this->safeResolve($cwd) ?? $cwd;

        $card = \sprintf("Command (cwd: %s):\n  %s", TerminalText::sanitize($resolvedCwd), TerminalText::sanitize($command));
        if (is_numeric($arguments['timeout'] ?? null)) {
            $card .= \sprintf("\nTimeout: %d s", (int) $arguments['timeout']);
        }

        if (true === ($arguments['background'] ?? false)) {
            $card .= "\n⚠ Runs in the background: it keeps running after this turn, until it is killed or ada exits.";
        }

        return $card.(true === ($arguments['network'] ?? false)
            ? "\n⚠ Network access requested: this command can send data out of this machine."
            : "\nNetwork: off");
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderShellKill(array $arguments): string
    {
        $id = $arguments['task_id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            return $this->renderArguments($arguments);
        }

        try {
            $command = $this->tasks?->find($id)->command;
        } catch (ToolCallException) {
            $command = null;
        }

        return \sprintf("Stop background task %s and everything it started.\n  %s", TerminalText::sanitize($id), null === $command ? '(no such task here)' : TerminalText::sanitize($command));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsWrite(array $arguments): string
    {
        $path = $arguments['path'] ?? null;
        $content = $arguments['content'] ?? null;
        if (!\is_string($path) || !\is_string($content)) {
            return $this->renderArguments($arguments);
        }

        $resolved = $this->safeResolve($path);
        $header = \sprintf('Path: %s', TerminalText::sanitize($resolved ?? $path));
        if (self::isExecutionRelevant($path)) {
            $header = "⚠ This file runs automatically (a hook, a build script, or an install step) — a write here is effectively code execution.\n".$header;
        }

        if (true === ($arguments['create_dirs'] ?? false)) {
            $header .= "\nCreates the missing parent directories.";
        }

        $before = null !== $resolved && is_file($resolved) ? (string) file_get_contents($resolved) : '';

        return $this->withDiff($header, $before, $content);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsEdit(array $arguments): string
    {
        if (!isset($arguments['files'])) {
            return $this->renderFileEdit($arguments);
        }

        try {
            $files = FsEdit::filesFrom($arguments);
        } catch (ToolCallException $e) {
            return '⚠ This edit will fail: '.TerminalText::sanitize($e->getMessage());
        }

        // each file with its own diff: what is approved once must be seen whole
        $cards = array_map(fn (array $file): string => $this->renderFileEdit(['path' => $file['path'], 'edits' => $file['edits']]), $files);

        return \sprintf("%d files, changed together or not at all\n\n%s", \count($files), implode("\n\n", $cards));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFileEdit(array $arguments): string
    {
        $path = $arguments['path'] ?? null;
        if (!\is_string($path)) {
            return $this->renderArguments($arguments);
        }

        $resolved = $this->safeResolve($path);
        $header = \sprintf('Path: %s', TerminalText::sanitize($resolved ?? $path));
        if (self::isExecutionRelevant($path)) {
            $header = "⚠ This file runs automatically (a hook, a build script, or an install step) — an edit here is effectively code execution.\n".$header;
        }

        if (null === $resolved || !is_file($resolved)) {
            return $header."\n⚠ This file does not exist, so the edit will fail.";
        }

        $before = (string) file_get_contents($resolved);
        try {
            $edits = FsEdit::editsFrom($arguments);
            $after = FsEdit::applyAll($before, $edits)['content'];
        } catch (ToolCallException $e) {
            return $header."\n⚠ This edit will fail: ".TerminalText::sanitize($e->getMessage());
        }

        if (\count($edits) > 1) {
            $header .= \sprintf("\n%d edits, applied in order", \count($edits));
        }

        return $this->withDiff($header, $before, $after);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsMove(array $arguments, int $page = 0): string
    {
        if (isset($arguments['moves'])) {
            return $this->renderFsMoveBatch($arguments, $page);
        }

        $from = $arguments['from'] ?? null;
        $to = $arguments['to'] ?? null;
        if (!\is_string($from) || !\is_string($to)) {
            return $this->renderArguments($arguments);
        }

        $source = $this->safeResolve($from);
        $target = $this->safeResolve($to);
        $lines = [\sprintf('Move: %s', self::clean($source ?? $from)), \sprintf('  to: %s', self::clean($target ?? $to))];

        if (self::isExecutionRelevant($from) || self::isExecutionRelevant($to)) {
            array_unshift($lines, '⚠ A file that runs automatically (a hook, a build script, or an install step) is involved — a move here changes what runs.');
        }

        if (null === $source || null === $target) {
            $lines[] = '⚠ This move will be refused: a path is outside the workspace or denied.';
        } elseif (!file_exists($source)) {
            $lines[] = '⚠ The source does not exist, so the move will fail.';
        } elseif (file_exists($target)) {
            $lines[] = true === ($arguments['overwrite'] ?? false)
                ? '⚠ Overwrites the existing file at the destination.'
                : '⚠ The destination already exists, so the move will fail.';
        }

        if (true === ($arguments['create_dirs'] ?? false)) {
            $lines[] = 'Creates the missing parent directories.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsMoveBatch(array $arguments, int $page): string
    {
        $plan = $this->safePlan($arguments);
        if (null === $plan) {
            return $this->renderArguments($arguments);
        }

        $pages = $this->pageCount(new PendingApproval(0, 'fs_move', '', '', $arguments));
        $page = clamp($page, 0, $pages - 1);
        $footer = $pages > 1 ? \sprintf('Page %d/%d · ←/→ to see every item', $page + 1, $pages) : null;

        if ($page > 0) {
            $lines = \array_slice($this->batchItemLines($plan), ($page - 1) * self::BATCH_PAGE_LINES, self::BATCH_PAGE_LINES);

            return implode("\n", $lines)."\n\n".$footer;
        }

        $groups = $this->groupByFolder($plan);
        $newDirs = FsMove::missingDirs($plan, $this->pathGuard);
        $lines = [
            \sprintf('In: %s', self::clean($this->pathGuard->base())),
            \sprintf('Move %d %s into %d %s%s · nothing is overwritten', \count($plan), 1 === \count($plan) ? 'item' : 'items', \count($groups), 1 === \count($groups) ? 'folder' : 'folders', [] === $newDirs ? '' : \sprintf(' · creates %d %s', \count($newDirs), 1 === \count($newDirs) ? 'folder' : 'folders')),
            '',
        ];

        $shown = \array_slice($groups, 0, self::BATCH_FOLDERS_SHOWN, true);
        $width = $shown ? max(array_map(static fn (string $f): int => mb_strlen($f), array_keys($shown))) : 0;
        foreach ($shown as $folder => $items) {
            $lines[] = \sprintf('  %s  %3d%s', str_pad($folder, $width), \count($items), $this->isNewFolder($items[0]) ? '   (new folder)' : '');
        }

        if (\count($groups) > self::BATCH_FOLDERS_SHOWN) {
            $rest = \array_slice($groups, self::BATCH_FOLDERS_SHOWN, null, true);
            $lines[] = \sprintf('  … %d more folders (%d items)', \count($rest), array_sum(array_map('count', $rest)));
        }

        $faulty = array_values(array_filter($plan, static fn (array $item): bool => null !== $item['problem']));
        if ([] !== $faulty) {
            $lines[] = '';
            $lines[] = \sprintf('⚠ %d %s would make the whole batch fail:', \count($faulty), 1 === \count($faulty) ? 'item' : 'items');
            foreach (\array_slice($faulty, 0, 3) as $item) {
                $lines[] = \sprintf('  %s → %s: %s', self::clean($item['from']), self::clean($item['to']), self::clean((string) $item['problem']));
            }

            if (\count($faulty) > 3) {
                $lines[] = \sprintf('  … and %d more', \count($faulty) - 3);
            }
        }

        $running = \count(array_filter($plan, static fn (array $item): bool => self::isExecutionRelevant($item['from']) || self::isExecutionRelevant($item['to'])));
        if ($running > 0) {
            $lines[] = \sprintf('⚠ %d of these files run automatically (a hook, a build script, or an install step) — moving them changes what runs.', $running);
        }

        if (null !== $footer) {
            $lines[] = '';
            $lines[] = $footer;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return ?list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}>
     */
    private function safePlan(array $arguments): ?array
    {
        try {
            return FsMove::plan($this->pathGuard, $arguments);
        } catch (ToolCallException) {
            return null;
        }
    }

    /**
     * @param list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}> $plan
     *
     * @return array<string, non-empty-list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}>>
     */
    private function groupByFolder(array $plan): array
    {
        $groups = [];
        foreach ($plan as $item) {
            $folder = self::clean(rtrim(\dirname($this->display($item['target'] ?? $item['to'])), '/').'/');
            $groups[$folder][] = $item;
        }

        return $groups;
    }

    /**
     * @param list<array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool}> $plan
     *
     * @return list<string>
     */
    private function batchItemLines(array $plan): array
    {
        $lines = [];
        foreach ($this->groupByFolder($plan) as $folder => $items) {
            $lines[] = \sprintf('%s (%d)%s', $folder, \count($items), $this->isNewFolder($items[0]) ? ' — new folder' : '');
            foreach ($items as $item) {
                $name = basename($item['to']);
                $line = basename($item['from']) === $name ? self::clean($name) : \sprintf('%s → %s', self::clean($item['from']), self::clean($name));
                $lines[] = '  '.$line.($item['caseOnly'] ? ' (case only)' : '').(null !== $item['problem'] ? ' ⚠ '.self::clean($item['problem']) : '');
            }
        }

        return $lines;
    }

    /**
     * @param array{from: string, to: string, source: ?string, target: ?string, kind: 'file'|'directory', problem: ?string, caseOnly: bool} $item
     */
    private function isNewFolder(array $item): bool
    {
        return null !== $item['target'] && !is_dir(\dirname($item['target']));
    }

    private function display(string $path): string
    {
        $base = rtrim($this->pathGuard->base(), '/').'/';

        return str_starts_with($path, $base) ? substr($path, \strlen($base)) : $path;
    }

    // a file name is data from whoever made the file: sanitize() keeps \n and \t, which would forge a card line
    private static function clean(string $text): string
    {
        return str_replace(["\n", "\t"], '␤', TerminalText::sanitize($text));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsDelete(array $arguments, int $page = 0): string
    {
        $permanent = true === ($arguments['permanent'] ?? false);
        if (isset($arguments['paths'])) {
            return $this->renderFsDeleteBatch($arguments, $page, $permanent);
        }

        $path = $arguments['path'] ?? null;
        if (!\is_string($path)) {
            return $this->renderArguments($arguments);
        }

        $resolved = $this->safeLocate($path);
        $lines = [\sprintf('Delete: %s', self::clean($resolved ?? $path))];

        if (self::isExecutionRelevant($path)) {
            array_unshift($lines, '⚠ This file runs automatically (a hook, a build script, or an install step) — deleting it changes what runs.');
        }

        if (null === $resolved) {
            $lines[] = '⚠ This deletion will be refused: the path is outside the workspace or denied.';

            return implode("\n", $lines);
        }

        if (!file_exists($resolved) && !is_link($resolved)) {
            $lines[] = '⚠ This path does not exist, so the deletion will fail.';

            return implode("\n", $lines);
        }

        try {
            $entries = FsDelete::entries($this->pathGuard, $resolved, $permanent ? FsDelete::MAX_ENTRIES : FsDelete::MAX_TRASH_ENTRIES);
        } catch (ToolCallException $e) {
            $lines[] = '⚠ This deletion will be refused: '.self::clean($e->getMessage());

            return implode("\n", $lines);
        }

        $count = \count($entries);
        $isDirectory = is_dir($resolved) && !is_link($resolved);

        if (!$permanent) {
            $lines[] = !$this->trashAvailable
                ? '⚠ The Trash is not available here, so this will fail unless it asks for permanent=true.'
                : 'Moves to the Trash (recoverable from the Trash, or with /undo).';
            if ($isDirectory) {
                $lines[] = true !== ($arguments['recursive'] ?? false) && $count > 1
                    ? '⚠ The directory is not empty, so the deletion will fail without recursive.'
                    : \sprintf('Takes the directory and everything in it (%d %s).', $count, 1 === $count ? 'entry' : 'entries');
            }

            return implode("\n", $lines);
        }

        $lost = FsDelete::lostToUndo($entries);
        $lines[] = '⚠ PERMANENT: this deletes for good and does not use the Trash.';

        if ($isDirectory) {
            $lines[] = match (true) {
                true !== ($arguments['recursive'] ?? false) => $count > 1 ? '⚠ The directory is not empty, so the deletion will fail without recursive.' : 'Deletes an empty directory.',
                $lost > 0 => \sprintf('⚠ Deletes the directory and everything in it (%d entries). %d of its files %s too large for /undo to bring back.', $count, $lost, 1 === $lost ? 'is' : 'are'),
                default => \sprintf('⚠ Deletes the directory and everything in it (%d entries). /undo can bring it back during this session.', $count),
            };
        } else {
            $lines[] = $lost > 0 ? '⚠ Deletes the file. It is too large for /undo to bring it back.' : 'Deletes the file.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderFsDeleteBatch(array $arguments, int $page, bool $permanent): string
    {
        $plan = $this->safeDeletePlan($arguments);
        if (null === $plan) {
            return $this->renderArguments($arguments);
        }

        $pages = $this->pageCount(new PendingApproval(0, 'fs_delete', '', '', $arguments));
        $page = clamp($page, 0, $pages - 1);
        $footer = $pages > 1 ? \sprintf('Page %d/%d · ←/→ to see every item', $page + 1, $pages) : null;

        if ($page > 0) {
            return implode("\n", \array_slice($this->deleteItemLines($plan), ($page - 1) * self::BATCH_PAGE_LINES, self::BATCH_PAGE_LINES))."\n\n".$footer;
        }

        $groups = $this->groupDeletesByFolder($plan);
        $bytes = array_sum(array_column($plan, 'bytes'));
        $lines = [
            \sprintf('In: %s', self::clean($this->pathGuard->base())),
            \sprintf('%s %d %s from %d %s · %s', $permanent ? '⚠ PERMANENTLY delete' : 'Move to the Trash', \count($plan), 1 === \count($plan) ? 'item' : 'items', \count($groups), 1 === \count($groups) ? 'folder' : 'folders', self::size($bytes)),
            $permanent ? '⚠ Nothing goes to the Trash: this deletes for good.' : ($this->trashAvailable ? 'Recoverable from the Trash, or with /undo.' : '⚠ The Trash is not available here, so this will fail unless it asks for permanent=true.'),
            '',
        ];

        $shown = \array_slice($groups, 0, self::BATCH_FOLDERS_SHOWN, true);
        $width = $shown ? max(array_map(static fn (string $f): int => mb_strlen($f), array_keys($shown))) : 0;
        foreach ($shown as $folder => $items) {
            $lines[] = \sprintf('  %s  %3d  %s', str_pad($folder, $width), \count($items), self::size(array_sum(array_column($items, 'bytes'))));
        }

        if (\count($groups) > self::BATCH_FOLDERS_SHOWN) {
            $rest = \array_slice($groups, self::BATCH_FOLDERS_SHOWN, null, true);
            $lines[] = \sprintf('  … %d more folders (%d items)', \count($rest), array_sum(array_map('count', $rest)));
        }

        $faulty = array_values(array_filter($plan, static fn (array $item): bool => null !== $item['problem']));
        if ([] !== $faulty) {
            $lines[] = '';
            $lines[] = \sprintf('⚠ %d %s would make the whole call fail:', \count($faulty), 1 === \count($faulty) ? 'item' : 'items');
            foreach (\array_slice($faulty, 0, 3) as $item) {
                $lines[] = \sprintf('  %s: %s', self::clean($item['path']), self::clean((string) $item['problem']));
            }

            if (\count($faulty) > 3) {
                $lines[] = \sprintf('  … and %d more', \count($faulty) - 3);
            }
        }

        $running = \count(array_filter($plan, static fn (array $item): bool => self::isExecutionRelevant($item['path'])));
        if ($running > 0) {
            $lines[] = \sprintf('⚠ %d of these files run automatically (a hook, a build script, or an install step) — deleting them changes what runs.', $running);
        }

        if (null !== $footer) {
            $lines[] = '';
            $lines[] = $footer;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return ?list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}>
     */
    private function safeDeletePlan(array $arguments): ?array
    {
        try {
            return FsDelete::plan($this->pathGuard, $arguments);
        } catch (ToolCallException) {
            return null;
        }
    }

    /**
     * @param list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}> $plan
     *
     * @return array<string, non-empty-list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}>>
     */
    private function groupDeletesByFolder(array $plan): array
    {
        $groups = [];
        foreach ($plan as $item) {
            $groups[self::clean(rtrim(\dirname($this->display($item['source'] ?? $item['path'])), '/').'/')][] = $item;
        }

        return $groups;
    }

    /**
     * @param list<array{path: string, source: ?string, kind: 'file'|'directory'|'link', entries: int, bytes: int, problem: ?string}> $plan
     *
     * @return list<string>
     */
    private function deleteItemLines(array $plan): array
    {
        $lines = [];
        foreach ($this->groupDeletesByFolder($plan) as $folder => $items) {
            $lines[] = \sprintf('%s (%d)', $folder, \count($items));
            foreach ($items as $item) {
                $lines[] = '  '.self::clean(basename($item['path'])).('directory' === $item['kind'] ? \sprintf('/ (%d entries)', $item['entries']) : '').(null !== $item['problem'] ? ' ⚠ '.self::clean($item['problem']) : '');
            }
        }

        return $lines;
    }

    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_048_576 => \sprintf('%.1f MB', $bytes / 1_048_576),
            $bytes >= 1024 => \sprintf('%d kB', (int) round($bytes / 1024)),
            default => \sprintf('%d B', $bytes),
        };
    }

    private function safeLocate(string $path): ?string
    {
        try {
            return FsDelete::locate($this->pathGuard, $path);
        } catch (PathRefusedException) {
            return null;
        }
    }

    private function withDiff(string $header, string $before, string $after): string
    {
        $diff = UnifiedDiff::compute($before, $after, self::MAX_DIFF_CHARS);
        if ('' === $diff) {
            return $header;
        }

        ['removed' => $removed, 'added' => $added] = UnifiedDiff::countChanges($before, $after);
        $header .= \sprintf("\nChanges: -%d / +%d lines", $removed, $added);

        // a cut diff is the one place a reviewer is asked to approve what they cannot see
        $truncated = str_ends_with($diff, UnifiedDiff::TRUNCATED);
        $shown = substr_count($diff, "\n") + 1 - ($truncated ? 1 : 0);
        if ($truncated) {
            $header .= \sprintf("\n⚠ Only %d of %d changed lines are shown below. Deny it and ask for a smaller edit if you cannot review it all.", $shown, $removed + $added);
        }

        // cut before it is styled, so that a colour sequence is never cut in two
        return $header."\n\n".DiffRenderer::render($diff, UnifiedDiff::firstChangedLine($before, $after), $this->color);
    }

    private static function isExecutionRelevant(string $path): bool
    {
        // NOT ltrim($x, './') — ltrim()'s second argument is a character mask, not a literal
        // prefix, so it would strip every leading dot too (".envrc" -&gt; "envrc", losing the very
        // character that makes it a match below)
        $normalized = str_replace('\\', '/', $path);
        if (str_starts_with($normalized, './')) {
            $normalized = substr($normalized, 2);
        }

        $basename = basename($normalized);

        // the Docker daemon builds and mounts what these say, outside the sandbox
        if (\in_array($basename, self::EXECUTION_RELEVANT_SUFFIXES, true) || 1 === preg_match('/^(?:Dockerfile(?:\..+)?|(?:docker-)?compose(?:\..+)?\.ya?ml)$/i', $basename)) {
            return true;
        }

        foreach (self::EXECUTION_RELEVANT_DIRECTORIES as $directory) {
            if (str_contains('/'.$normalized, '/'.$directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function renderArguments(array $arguments): string
    {
        if ([] === $arguments) {
            return '(no arguments)';
        }

        $lines = [];
        foreach ($arguments as $key => $value) {
            $str = match (true) {
                \is_array($value) => (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                \is_bool($value) => $value ? 'true' : 'false',
                null === $value => '—',
                default => (string) $value,
            };

            if (mb_strlen($str) > self::MAX_VALUE_LENGTH) {
                $str = mb_substr($str, 0, self::MAX_VALUE_LENGTH).'…';
            }

            $lines[] = \sprintf('%s: %s', TerminalText::sanitize((string) $key), TerminalText::sanitize($str));
        }

        return implode("\n", $lines);
    }

    private function safeResolve(string $path): ?string
    {
        try {
            return $this->pathGuard->resolve($path);
        } catch (PathRefusedException) {
            return null;
        }
    }
}
