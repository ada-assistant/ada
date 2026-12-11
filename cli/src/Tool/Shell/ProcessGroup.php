<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Puts a command in a process group of its own and signals that group as a whole, so a stopped
 * command takes the children it started along. Symfony\Process offers no such control and the CLI
 * requires neither ext-pcntl nor ext-posix: a launcher (`setsid`, else Perl's `setpgrp`) goes in
 * front of the argv, outside the sandbox, and a `kill` of the negative pid does the rest. Without
 * either, it degrades to `Process::stop()` on the leader alone.
 */
final readonly class ProcessGroup
{
    private const string PERL_LAUNCHER = 'setpgrp(0, 0); exec {$ARGV[0]} @ARGV or die "exec: $!\n"';

    /**
     * @param list<string> $launcher
     */
    public function __construct(private array $launcher = [])
    {
    }

    /**
     * @param (\Closure(string): ?string)|null $findExecutable
     */
    public static function detect(?\Closure $findExecutable = null): self
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            return new self();
        }
        $findExecutable ??= static fn (string $name): ?string => (new ExecutableFinder())->find($name);

        if (null !== ($setsid = $findExecutable('setsid'))) {
            return new self([$setsid]);
        }
        if (null !== ($perl = $findExecutable('perl'))) {
            return new self([$perl, '-e', self::PERL_LAUNCHER]);
        }

        return new self();
    }

    public function isAvailable(): bool
    {
        return [] !== $this->launcher;
    }

    /**
     * @param non-empty-list<string> $argv
     *
     * @return non-empty-list<string>
     */
    public function wrap(array $argv): array
    {
        return [...$this->launcher, ...$argv];
    }

    public function signal(?int $pgid, string $signal): void
    {
        if (!$this->isAvailable() || null === $pgid || $pgid <= 1 || 1 !== preg_match('/^[A-Z]+$/', $signal)) {
            return;
        }

        (new Process(['/bin/sh', '-c', 'kill -s "$0" -- "-$1" 2>/dev/null', $signal, (string) $pgid]))->run();
    }

    // SIGTERM to the group, a grace period for the leader to go, then SIGKILL to whatever is left
    public function terminate(Process $process, ?int $pgid, float $grace = 3.0): void
    {
        if (!$this->isAvailable() || null === $pgid) {
            $process->stop($grace);

            return;
        }

        if ($process->isRunning()) {
            $this->signal($pgid, 'TERM');
            self::waitForExit($process, $grace);
        }
        $this->signal($pgid, 'KILL');
        $process->stop(0);
    }

    private static function waitForExit(Process $process, float $grace): void
    {
        $deadline = microtime(true) + $grace;
        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(25_000);
        }
    }
}
