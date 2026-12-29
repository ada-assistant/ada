<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\EnvironmentFilter;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Sandbox\PackageCaches;
use Ada\Cli\Sandbox\Sandbox;
use Ada\Cli\Sandbox\SandboxException;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\Interruption;
use Ada\Cli\Tool\Shell\KeptOutputs;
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

    public function __construct(private readonly PathGuard $pathGuard, private readonly Sandbox $sandbox, ?ProcessGroup $group = null, private readonly ?BackgroundTasks $tasks = null, private readonly ?Interruption $interruption = null, private readonly ?PackageCaches $caches = null, private readonly ?KeptOutputs $kept = null)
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

    // how much a command may write before this tool stops it outright: comfortably above
    // MAX_OUTPUT_CHARS (truncate() below still trims the result down to that), so ordinary output is
    // never cut short. The output goes to files, never to pipes read by Symfony\Process: its read
    // loop does not return while a pipe keeps refilling, so a command printing faster than PHP reads
    // (`yes` on a second core) kept this tool from checking the ceiling or the timeout. Not a
    // byte-exact bound: the command keeps writing for one poll interval and the time a signal takes.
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
        // apart from $tmp, which the sandboxed command can write to: its output is not its to edit
        $capture = $this->createTemporaryDirectory();
        try {
            return $this->run($command, $cwdArgument, $cwd, $tmp, $capture, $timeout, $network, $onOutput);
        } finally {
            self::removeDirectory($tmp);
            self::removeDirectory($capture);
        }
    }

    /**
     * A hook's command: run like any other, in the sandbox and without network, from the working
     * directory, with `$environment` added to what a command sees.
     *
     * @param array<string, string> $environment
     *
     * @return array{exit_code: ?int, output: string, timed_out: bool}
     */
    public function runHook(string $command, array $environment, int $timeout): array
    {
        $tmp = $this->createTemporaryDirectory();
        $capture = $this->createTemporaryDirectory();
        try {
            $result = json_decode($this->run($command, '.', $this->pathGuard->base(), $tmp, $capture, clamp($timeout, 1, self::MAX_TIMEOUT_SECONDS), false, static function (array $lines): void {
            }, $environment), true);
        } finally {
            self::removeDirectory($tmp);
            self::removeDirectory($capture);
        }

        return [
            'exit_code' => \is_int($result['exit_code'] ?? null) ? $result['exit_code'] : null,
            'output' => trim(($result['stdout'] ?? '')."\n".($result['stderr'] ?? '')),
            'timed_out' => true === ($result['timed_out'] ?? false) || isset($result['interrupted']),
        ];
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
            return $this->sandbox->wrap($command, $this->pathGuard->root(), $tmp, $network, $this->pathGuard->denyList(), $this->cacheDirectory());
        } catch (SandboxException $e) {
            throw ToolCallException::because($e->getMessage());
        }
    }

    private bool $cacheResolved = false;
    private ?string $cacheDirectory = null;

    // resolved once: the directory is created at the first command, not when the tool is built
    private function cacheDirectory(): ?string
    {
        if (!$this->cacheResolved) {
            $this->cacheResolved = true;
            $this->cacheDirectory = $this->caches?->ensure();
        }

        return $this->cacheDirectory;
    }

    /**
     * @param array<string, string> $extra a hook's own variables
     *
     * @return array<string, string|false>
     */
    private function environment(string $tmp, array $extra = []): array
    {
        $cache = $this->cacheDirectory();

        // the user's own cache settings would point back into the hidden home directory
        return ['TMPDIR' => $tmp] + self::GIT_HARDENING + $extra + (null === $cache ? [] : PackageCaches::environment($cache)) + EnvironmentFilter::forProcess();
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

        $task = $tasks->start(new Process($argv, $cwd, $this->environment($tmp), null, null), $command, $cwdArgument, $tmp);

        return ToolOutput::encode(['task_id' => $task->id, 'command' => $command, 'cwd' => $cwdArgument, 'background' => true, 'status' => 'running']);
    }

    /**
     * @param \Closure(list<string>): void $onOutput
     * @param array<string, string>|null   $hook     a hook's variables; its output is not kept
     */
    private function run(string $command, string $cwdArgument, string $cwd, string $tmp, string $capture, int $timeout, bool $network, \Closure $onOutput, ?array $hook = null): string
    {
        $files = ['stdout' => $capture.'/stdout', 'stderr' => $capture.'/stderr'];
        // the redirection is set up outside the sandbox, which then inherits two open descriptors
        $argv = $this->group->wrap(['/bin/sh', '-c', 'exec "$@" >"$0/stdout" 2>"$0/stderr"', $capture, ...$this->wrap($command, $tmp, $network)]);
        $process = new Process($argv, $cwd, $this->environment($tmp, $hook ?? []), null, (float) $timeout);
        $process->disableOutput();
        $process->start();
        $pgid = $process->getPid();

        $sizes = ['stdout' => 0, 'stderr' => 0];
        $timedOut = false;
        $interrupted = false;
        $this->interruption?->consume();
        try {
            while ($process->isRunning()) {
                $process->checkTimeout(); // throws ProcessTimedOutException past the call's timeout, matching run()'s own contract

                // Esc, Ctrl+C or a signal: the command and what it started stop now, what it printed is kept
                if (true === $this->interruption?->poll()) {
                    $interrupted = true;
                    $this->group->terminate($process, $pgid);
                    break;
                }

                $tail = '';
                clearstatcache();
                foreach ($files as $stream => $file) {
                    $size = (int) @filesize($file);
                    if ($size !== $sizes[$stream]) {
                        $sizes[$stream] = $size;
                        $tail .= self::read($file, max(0, $size - self::LIVE_TAIL_CHARS), self::LIVE_TAIL_CHARS);
                    }
                }
                if ('' !== $tail) {
                    $onOutput(self::lastLines($tail));
                }

                if (array_sum($sizes) > self::MAX_BUFFERED_CHARS) {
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

        $stdout = self::read($files['stdout'], 0, self::MAX_BUFFERED_CHARS);
        $stderr = self::read($files['stderr'], 0, self::MAX_BUFFERED_CHARS);

        $truncated = \strlen($stdout) > self::MAX_OUTPUT_CHARS || \strlen($stderr) > self::MAX_OUTPUT_CHARS;
        $outputId = $truncated && null === $hook ? $this->kept?->keep($stdout, $stderr) : null;

        return ToolOutput::encode([
            'command' => $command,
            'cwd' => $cwdArgument,
            'exit_code' => $process->getExitCode(),
            'timed_out' => $timedOut,
            ...($interrupted ? ['interrupted' => 'stopped by the user before it finished'] : []),
            'stdout' => self::truncate($stdout),
            'stderr' => self::truncate($stderr),
            'truncated' => $truncated,
            ...(null === $outputId ? [] : ['output_id' => $outputId, 'full_output' => 'kept: read it with shell_output and this output_id, by lines or with "search". Do not run the command again for it.']),
        ]);
    }

    private static function read(string $file, int $offset, int $length): string
    {
        $content = @file_get_contents($file, false, null, $offset, $length);

        return false === $content ? '' : $content;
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
