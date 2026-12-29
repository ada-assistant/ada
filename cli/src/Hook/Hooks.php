<?php

declare(strict_types=1);

namespace Ada\Cli\Hook;

use Ada\Cli\Mcp\CallDeadline;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\ApprovedFiles;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\XdgPaths;

/**
 * The commands a user, or a project the user approved, attaches to what ada does: before a tool
 * (a non-zero exit refuses the call), after a tool (what it prints is added to the result) and at the
 * end of a turn. A hook can only add a refusal or a note; it never widens what a tool may do.
 *
 * Every hook runs like a `shell_run`: in the sandbox, without network, from the working directory.
 * What it needs to know arrives in `ADA_HOOK_*` variables, never written into the command line: a
 * path or a command chosen by the model cannot become shell syntax.
 *
 * The project's file (`.agents/hooks.json`) belongs to a repository somebody else may have written:
 * it does nothing until the user approves it, and the approval holds for those exact bytes.
 */
final class Hooks
{
    public const string PROJECT_FILE = '.agents/hooks.json';
    public const int TIMEOUT_SECONDS = 30;
    public const int TURN_END_TIMEOUT_SECONDS = 10;
    private const int MAX_OUTPUT_CHARS = 2_000;
    private const int MAX_ARGUMENTS_BYTES = 32_768;

    /** @var list<Hook>|null the project's hooks as last approved in this session */
    private ?array $lastApproved = null;

    /**
     * @param (\Closure(string, array<string, string>, int): array{exit_code: ?int, output: string, timed_out: bool})|null $run          null where no command can run (no sandbox)
     * @param (\Closure(): ?string)|null                                                                                   $conversation
     */
    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly ApprovedFiles $approvals,
        private readonly ?string $personalPath,
        private readonly ?\Closure $run,
        private readonly ?AuditLog $auditLog = null,
        private readonly ?\Closure $conversation = null,
        private readonly ?string $sessionId = null,
        private readonly ?CallDeadline $deadline = null,
    ) {
    }

    public static function personalPath(): string
    {
        return XdgPaths::configDir().'/hooks.json';
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return ?string why the call is refused, null when no hook objects
     */
    public function before(string $tool, array $arguments): ?string
    {
        foreach ($this->active(HookEvent::BeforeTool, $tool) as $hook) {
            if (null === $this->run) {
                return \sprintf('A before_tool hook guards %s and cannot run here (no OS sandbox): the call is refused.', $tool);
            }

            $result = $this->execute($hook, self::environment($hook->event, $tool, $arguments), $timeout = $this->timeout());
            if (0 !== $result['exit_code']) {
                return \sprintf(
                    'Refused by a hook of the %s (`%s`)%s. Do not retry the same call.%s',
                    Hook::PROJECT === $hook->source ? 'project' : 'user',
                    self::shorten($hook->run, 120),
                    $result['timed_out'] ? ', which did not answer in time' : '',
                    '' === $result['output'] ? '' : "\n".$result['output'],
                );
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return ?string what the hooks printed, to add to the tool's result
     */
    public function after(string $tool, array $arguments): ?string
    {
        if (null === $this->run) {
            return null;
        }

        $notes = [];
        foreach ($this->active(HookEvent::AfterTool, $tool) as $hook) {
            $result = $this->execute($hook, self::environment($hook->event, $tool, $arguments), $timeout = $this->timeout());
            if ('' !== $result['output'] || 0 !== $result['exit_code']) {
                $notes[] = \sprintf(
                    'A hook ran after this call (`%s`, %s)%s',
                    self::shorten($hook->run, 120),
                    $result['timed_out'] ? 'stopped after '.$timeout.' s' : 'exit '.($result['exit_code'] ?? '?'),
                    '' === $result['output'] ? '.' : ":\n".$result['output'],
                );
            }
        }

        return [] === $notes ? null : implode("\n\n", $notes);
    }

    // what is left of the server's wait for this call, a hook's own limit at most
    private function timeout(): int
    {
        return (int) ($this->deadline?->within(self::TIMEOUT_SECONDS) ?? self::TIMEOUT_SECONDS);
    }

    /**
     * Whether an after_tool hook applies to this tool: it may rewrite the file the tool just wrote.
     */
    public function mayChangeFilesAfter(string $tool): bool
    {
        return null !== $this->run && [] !== $this->active(HookEvent::AfterTool, $tool);
    }

    /**
     * @return ?string the content of a file of the workspace as it is now, null when it cannot be read
     */
    public function contentOf(string $path): ?string
    {
        try {
            $resolved = $this->pathGuard->resolve($path);
        } catch (PathRefusedException) {
            return null;
        }

        $content = is_file($resolved) && !is_link($resolved) ? @file_get_contents($resolved) : false;

        return false === $content ? null : $content;
    }

    public function turnEnded(): void
    {
        if (null === $this->run) {
            return;
        }

        foreach ($this->active(HookEvent::TurnEnd, null) as $hook) {
            $this->execute($hook, ['ADA_HOOK_EVENT' => $hook->event->value], self::TURN_END_TIMEOUT_SECONDS);
        }
    }

    /**
     * @return array{runnable: bool, personal: array{path: ?string, error: ?string, hooks: list<Hook>}, project: array{exists: bool, approved: bool, held: list<Hook>, hash: ?string, error: ?string, hooks: list<Hook>}}
     */
    public function status(): array
    {
        $personal = null === $this->personalPath ? null : HookFile::read($this->personalPath, Hook::PERSONAL);
        $project = $this->projectFile();

        return [
            'runnable' => null !== $this->run,
            'personal' => ['path' => $this->personalPath, 'error' => $personal?->error, 'hooks' => $personal->hooks ?? []],
            'project' => [
                'exists' => null !== $project,
                'approved' => $approved = $this->projectIsApproved($project),
                // the file changed or went away since it was approved: its guards hold until the user decides
                'held' => $approved ? [] : array_values(array_filter($this->lastApproved ?? [], static fn (Hook $hook): bool => HookEvent::BeforeTool === $hook->event)),
                'hash' => null === $project?->error ? $project?->hash : null,
                'error' => $project?->error,
                'hooks' => $project->hooks ?? [],
            ],
        ];
    }

    /**
     * @return bool false when there is nothing valid to approve, or the file is no longer the one that was shown
     */
    public function approveProject(string $shownHash): bool
    {
        $project = $this->projectFile();
        // the bytes the user read, not whatever the file holds by now
        if (null === $project || null !== $project->error || null === $project->hash || !hash_equals($project->hash, $shownHash)) {
            return false;
        }

        $this->approvals->approve($this->pathGuard->root(), $project->hash);
        $this->lastApproved = $project->hooks;

        return true;
    }

    public function revokeProject(): void
    {
        $this->approvals->revoke($this->pathGuard->root());
        $this->lastApproved = null;
    }

    /**
     * Read again at every call: a file edited or pulled since the last one applies, or stops applying, at once.
     *
     * @return list<Hook>
     */
    private function active(HookEvent $event, ?string $tool): array
    {
        $hooks = null === $this->personalPath ? [] : (HookFile::read($this->personalPath, Hook::PERSONAL)->hooks ?? []);
        if ($this->projectIsApproved($project = $this->projectFile())) {
            $this->lastApproved = $project->hooks;
            array_push($hooks, ...$project->hooks);
        } elseif (null !== $this->lastApproved) {
            // a guard is not turned off by rewriting or removing its file: only the user does that
            array_push($hooks, ...array_filter($this->lastApproved, static fn (Hook $hook): bool => HookEvent::BeforeTool === $hook->event));
        }

        return array_values(array_filter($hooks, static fn (Hook $hook): bool => $hook->event === $event && (null === $tool || $hook->appliesTo($tool))));
    }

    /**
     * @phpstan-assert-if-true HookFile $project
     */
    private function projectIsApproved(?HookFile $project): bool
    {
        return null !== $project?->hash && $this->approvals->isApproved($this->pathGuard->root(), $project->hash);
    }

    private function projectFile(): ?HookFile
    {
        try {
            return HookFile::read($this->pathGuard->resolve(self::PROJECT_FILE), Hook::PROJECT);
        } catch (PathRefusedException) {
            return null;
        }
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit_code: ?int, output: string, timed_out: bool}
     */
    private function execute(Hook $hook, array $environment, int $timeout): array
    {
        \assert(null !== $this->run);
        $startedAt = microtime(true);
        try {
            $result = ($this->run)($hook->run, $environment, $timeout);
        } catch (\Throwable $e) {
            $result = ['exit_code' => null, 'output' => $e->getMessage(), 'timed_out' => false];
        }

        $output = trim($result['output']);
        $result['output'] = \strlen($output) > self::MAX_OUTPUT_CHARS ? mb_strcut($output, 0, self::MAX_OUTPUT_CHARS)."\n[…]" : $output;

        $this->auditLog?->record(
            (null === $this->conversation ? null : ($this->conversation)()) ?? '',
            'hook',
            ApprovalLedger::fingerprint(['event' => $hook->event->value, 'run' => $hook->run]),
            0 === $result['exit_code'] ? AuditDecision::Executed : AuditDecision::Error,
            (microtime(true) - $startedAt) * 1000,
            $hook->event->value.' '.$hook->source.' '.self::shorten($hook->run, 200),
            $this->sessionId,
        );

        return $result;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string>
     */
    private static function environment(HookEvent $event, string $tool, array $arguments): array
    {
        $paths = [];
        foreach ([$arguments, ...(\is_array($arguments['files'] ?? null) ? $arguments['files'] : [])] as $holder) {
            if (\is_array($holder) && \is_string($holder['path'] ?? null) && '' !== $holder['path'] && !str_contains($holder['path'], "\0")) {
                $paths[] = $holder['path'];
            }
        }

        $json = json_encode($arguments, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        $command = \is_string($arguments['command'] ?? null) ? str_replace("\0", '', $arguments['command']) : '';

        return [
            'ADA_HOOK_EVENT' => $event->value,
            'ADA_HOOK_TOOL' => $tool,
            'ADA_HOOK_PATH' => $paths[0] ?? '',
            'ADA_HOOK_PATHS' => implode("\n", $paths),
            'ADA_HOOK_COMMAND' => \strlen($command) > self::MAX_ARGUMENTS_BYTES ? '' : $command,
            'ADA_HOOK_ARGUMENTS' => false === $json || \strlen($json) > self::MAX_ARGUMENTS_BYTES ? '' : str_replace("\0", '', $json),
        ];
    }

    private static function shorten(string $text, int $length): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length).'…' : $text;
    }
}
