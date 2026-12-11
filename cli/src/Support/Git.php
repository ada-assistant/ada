<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

use Ada\Cli\Policy\EnvironmentFilter;
use Symfony\Component\Process\Process;

/**
 * The one place the CLI shells out to git without its sandbox. The overrides keep a hostile
 * repository's own config from running a command (`core.fsmonitor` is executed by `git status`,
 * an external diff driver or a textconv filter by `git diff`).
 */
final class Git
{
    public const array PREFIX = ['git', '--no-pager', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-c', 'log.showSignature=false'];

    /** options of every `git diff` the CLI runs: no program from the repository's config or attributes */
    public const array DIFF = ['diff', '--no-ext-diff', '--no-textconv', '--no-color'];

    /**
     * Whether `$root` is inside a git work tree (a sub-folder counts). A `.git` up the tree counts too, so a
     * code project is not taken for a folder of personal files where git cannot run.
     *
     * @param \Closure(list<string>): ?string $run
     */
    public static function isWorkTree(\Closure $run, string $root): bool
    {
        if ('true' === trim((string) $run([...self::PREFIX, 'rev-parse', '--is-inside-work-tree']))) {
            return true;
        }

        for ($dir = $root;; $dir = \dirname($dir)) {
            if (file_exists($dir.'/.git')) {
                return true;
            }

            if (\dirname($dir) === $dir) {
                return false;
            }
        }
    }

    /**
     * @return \Closure(list<string>): ?string runs a command in `$root` and returns its output, null on any failure
     */
    public static function runner(string $root, float $timeoutSeconds): \Closure
    {
        return static function (array $argv) use ($root, $timeoutSeconds): ?string {
            $process = new Process($argv, $root, EnvironmentFilter::forProcess(), null, $timeoutSeconds);
            try {
                $process->run();
            } catch (\Throwable) {
                return null;
            }

            return $process->isSuccessful() ? $process->getOutput() : null;
        };
    }
}
