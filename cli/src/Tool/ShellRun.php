<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\EnvironmentFilter;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Sandbox\SandboxException;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * `shell_run` — never read-only: every call is approved by a human server-side,
 * and Ada\Cli\Policy\CommandPolicy still gets a veto on the command text even once approved. The
 * subprocess environment is filtered (Ada\Cli\Policy\EnvironmentFilter) so an approved command
 * still cannot exfiltrate `ADA_TOKEN` or a cloud credential via `printenv`.
 *
 * The command runs inside an Ada\Cli\Sandbox\Sandbox (writes confined to the workspace and a
 * private temporary directory, no network unless the call asked for it): the approval decides
 * *whether* it runs, the sandbox bounds *what* it can touch.
 *
 * The argv is an array, so Symfony\Process prefixes it with `exec` and the signals reach the real
 * command rather than a lingering shell wrapper. The command also runs in a process group of its
 * own (Ada\Cli\Tool\Shell\ProcessGroup), which a timeout or a runaway output signals as a whole.
 * A grandchild the command backgrounds itself (`cmd &`, `nohup cmd &`) is never waited on, so it
 * cannot hold the approval prompt open, and it still outlives a command that ends on its own:
 * that is what `background: true` is for.
 */
final class ShellRun implements StreamingToolInterface
{
    private const int MAX_OUTPUT_CHARS = 8_000;
    private const int KEPT_HEAD_CHARS = 2_000;
    private const int KEPT_TAIL_CHARS = 6_000;
    private const int MAX_TIMEOUT_SECONDS = 300;
    private const int LIVE_LINES = 5;
    private const int LIVE_TAIL_CHARS = 4_000;

    // a folder of the workspace that merely looks like a bare repository must not have its config
    // (`core.fsmonitor`, an external diff) run by a `git status` that shell_read lets through unasked
    private const array GIT_HARDENING = [
        'GIT_CONFIG_COUNT' => '2',
        'GIT_CONFIG_KEY_0' => 'safe.bareRepository',
        'GIT_CONFIG_VALUE_0' => 'explicit',
        'GIT_CONFIG_KEY_1' => 'core.fsmonitor',
        'GIT_CONFIG_VALUE_1' => 'false',
    ];

    private readonly ProcessGroup $group;

    public function __construct(private readonly PathGuard $pathGuard, private readonly Sandbox $sandbox, ?ProcessGroup $group = null, private readonly ?BackgroundTasks $tasks = null)
    {
        $this->group = $group ?? ProcessGroup::detect();
    }

    public function name(): string
    {
        return 'shell_run';
    }

    public function title(): string
    {
        return 'Run a shell command';
    }

    public function description(): string
    {
        return 'Runs a shell command in the workspace. Always asks for approval. Sandboxed: writes stay in the workspace, network is off unless network is true.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'command' => ['type' => 'string', 'description' => 'The shell command line to run.'],
                'cwd' => ['type' => 'string', 'description' => 'Working directory, relative to the workspace root.', 'default' => '.'],
                'network' => ['type' => 'boolean', 'description' => 'Allow network access. Off by default: set it only for a command that needs it (package install, fetch). The user is told.', 'default' => false],
                'timeout' => ['type' => 'integer', 'description' => 'Timeout in seconds (capped at '.self::MAX_TIMEOUT_SECONDS.'). Ignored when background is true.', 'default' => 60, 'minimum' => 1],
                'background' => ['type' => 'boolean', 'description' => 'Start the command and return a task_id at once, for a server, a watcher or anything that runs long. Read it with shell_output, stop it with shell_kill; it ends with ada at the latest. At most 4 at a time. The user is told.', 'default' => false],
            ],
            'required' => ['command'],
        ];
    }

    // a hard ceiling on what run()'s own internal buffer is allowed to reach before this tool
    // stops the process outright — comfortably above MAX_OUTPUT_CHARS (truncate() below still
    // trims the result down to that) so ordinary output is never cut short by this, but nowhere
    // near unbounded. Symfony\Process doesn't offer a way to cap that internal buffering, so this is
    // enforced from the output callback instead: still a real bound (a command that only ever
    // produces output in bursts smaller than this cannot outrun it), just not a byte-exact one —
    // some slop is possible between one callback tick crossing the ceiling and stop() landing.
    private const int MAX_BUFFERED_CHARS = 2_000_000;

    // between polls of the running process, while waiting to see whether MAX_BUFFERED_CHARS was
    // crossed
    private const float POLL_INTERVAL_SECONDS = 0.05;

    public function call(array $arguments): string
    {
        return $this->callStreaming($arguments, static function (array $lines): void {
        });
    }

    public function callStreaming(array $arguments, \Closure $onOutput): string
    {
        $command = isset($arguments['command']) ? (string) $arguments['command'] : throw ToolCallException::because('"command" is required.');
        $cwdArgument = (string) ($arguments['cwd'] ?? '.');
        $timeout = clamp((int) ($arguments['timeout'] ?? 60), 1, self::MAX_TIMEOUT_SECONDS);
        $network = true === ($arguments['network'] ?? false);

        $cwd = $this->pathGuard->resolve($cwdArgument);
        if (!is_dir($cwd)) {
            throw ToolCallException::because(\sprintf('"%s" is not a directory.', $cwdArgument));
        }

        if (true === ($arguments['background'] ?? false)) {
            return $this->startInBackground($command, $cwdArgument, $cwd, $network);
        }

        $tmp = $this->createTemporaryDirectory();
        try {
            return $this->run($command, $cwdArgument, $cwd, $tmp, $timeout, $network, $onOutput);
        } finally {
            self::removeDirectory($tmp);
        }
    }

    public static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }

    private function createTemporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().'/ada-shell-'.bin2hex(random_bytes(8));
        if (!mkdir($directory, 0o700) && !is_dir($directory)) {
            throw ToolCallException::because('Cannot create a temporary directory for the command.');
        }

        return realpath($directory) ?: $directory;
    }

    /**
     * @return non-empty-list<string>
     */
    private function wrap(string $command, string $tmp, bool $network): array
    {
        try {
            return $this->sandbox->wrap($command, $this->pathGuard->root(), $tmp, $network, $this->pathGuard->denyList());
        } catch (SandboxException $e) {
            throw ToolCallException::because($e->getMessage());
        }
    }

    private function startInBackground(string $command, string $cwdArgument, string $cwd, bool $network): string
    {
        $tasks = $this->tasks ?? throw ToolCallException::because('Background commands are not available here.');

        $tmp = $this->createTemporaryDirectory();
        try {
            $argv = $this->group->wrap($this->wrap($command, $tmp, $network));
        } catch (ToolCallException $e) {
            self::removeDirectory($tmp);

            throw $e;
        }

        $task = $tasks->start(new Process($argv, $cwd, ['TMPDIR' => $tmp] + self::GIT_HARDENING + EnvironmentFilter::forProcess(), null, null), $command, $cwdArgument, $tmp);

        return ToolOutput::encode(['task_id' => $task->id, 'command' => $command, 'cwd' => $cwdArgument, 'background' => true, 'status' => 'running']);
    }

    /**
     * @param \Closure(list<string>): void $onOutput
     */
    private function run(string $command, string $cwdArgument, string $cwd, string $tmp, int $timeout, bool $network, \Closure $onOutput): string
    {
        $argv = $this->group->wrap($this->wrap($command, $tmp, $network));
        $process = new Process($argv, $cwd, ['TMPDIR' => $tmp] + self::GIT_HARDENING + EnvironmentFilter::forProcess(), null, (float) $timeout);

        // tracked from the chunks the callback itself receives, never by calling
        // $process->getOutput()/getErrorOutput() from inside it — either one re-enters
        // Symfony\Process's own pipe-reading machinery and invokes this same callback again
        // before returning, recursing without end until the interpreter aborts
        $seenChars = 0;
        $tail = '';
        $changed = false;
        $process->start(static function (string $type, string $chunk) use (&$seenChars, &$tail, &$changed): void {
            $seenChars += \strlen($chunk);
            $tail = substr($tail.$chunk, -self::LIVE_TAIL_CHARS);
            $changed = true;
        });
        $pgid = $process->getPid();

        // stop() is called from *here*, in the outer loop — never from inside the output
        // callback. Symfony\Process's own stop()/checkTimeout() internally re-invoke that
        // callback while they poll for the process to actually exit; a callback that itself calls
        // stop() again gets re-entered from within that very wait, and on a command producing
        // output faster than a signal can land (`yes`), that reentrant chain has, in practice,
        // exhausted the PHP stack before the guard flag ever caught up. A callback that only ever
        // increments a counter has nothing left to recurse through.
        $timedOut = false;
        try {
            while ($process->isRunning()) {
                $process->checkTimeout(); // throws ProcessTimedOutException past the call's timeout, matching run()'s own contract

                if ($changed) {
                    $changed = false;
                    $onOutput(self::lastLines($tail));
                }

                if ($seenChars > self::MAX_BUFFERED_CHARS) {
                    $this->group->terminate($process, $pgid);
                    break;
                }

                usleep((int) (self::POLL_INTERVAL_SECONDS * 1_000_000));
            }
        } catch (ProcessTimedOutException) {
            $timedOut = true;
            // checkTimeout() stopped the leader only
            $this->group->signal($pgid, 'KILL');
        }

        $stdout = $process->getOutput();
        $stderr = $process->getErrorOutput();

        return ToolOutput::encode([
            'command' => $command,
            'cwd' => $cwdArgument,
            'exit_code' => $process->getExitCode(),
            'timed_out' => $timedOut,
            'stdout' => self::truncate($stdout),
            'stderr' => self::truncate($stderr),
            'truncated' => \strlen($stdout) > self::MAX_OUTPUT_CHARS || \strlen($stderr) > self::MAX_OUTPUT_CHARS,
        ]);
    }

    /**
     * @return list<string>
     */
    private static function lastLines(string $tail): array
    {
        $lines = preg_split('/\r\n|\r|\n/', rtrim($tail)) ?: [];

        return \array_slice(array_values(array_filter($lines, static fn (string $line): bool => '' !== trim($line))), -self::LIVE_LINES);
    }

    /**
     * Keeps the start and, above all, the end: what a build or a test run has to say is last.
     */
    public static function truncate(string $text): string
    {
        $length = \strlen($text);
        if ($length <= self::MAX_OUTPUT_CHARS) {
            return $text;
        }

        $head = mb_strcut($text, 0, self::KEPT_HEAD_CHARS);
        $tail = mb_strcut($text, $length - self::KEPT_TAIL_CHARS);

        // prefer whole lines when one is close enough to the cut
        $lastBreak = strrpos($head, "\n");
        if (false !== $lastBreak && $lastBreak > self::KEPT_HEAD_CHARS / 2) {
            $head = substr($head, 0, $lastBreak);
        }
        $firstBreak = strpos($tail, "\n");
        if (false !== $firstBreak && $firstBreak < self::KEPT_TAIL_CHARS / 2) {
            $tail = substr($tail, $firstBreak + 1);
        }
        $omitted = $length - \strlen($head) - \strlen($tail);

        return $head."\n… [{$omitted} chars omitted in the middle; do not re-run the identical command expecting more] …\n".$tail;
    }
}
