<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

use Ada\Cli\Policy\EnvironmentFilter;
use Ada\Cli\Support\Git;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Finds the forge behind the workspace's git remote (the one the current branch tracks, else
 * `origin`) and the CLI that speaks to it. Nothing here reaches the network.
 */
final class ForgeDetector
{
    private const float TIMEOUT_SECONDS = 2.0;

    /**
     * @param \Closure(list<string>): ?string          $run       runs a command in the workspace root, null on any failure
     * @param (\Closure(ForgeType, string): bool)|null $knowsHost whether the CLI of that forge is signed in to this host
     */
    public static function detect(\Closure $run, ExecutableFinder $finder = new ExecutableFinder(), ?\Closure $knowsHost = null): ?Forge
    {
        $remote = self::remote($run);
        $parsed = self::parse((string) $run([...Git::PREFIX, 'remote', 'get-url', $remote]));
        if (null === $parsed && 'origin' !== $remote) {
            $remote = 'origin';
            $parsed = self::parse((string) $run([...Git::PREFIX, 'remote', 'get-url', $remote]));
        }
        if (null === $parsed) {
            return null;
        }

        [$host, $repository] = $parsed;
        $binaries = [];
        foreach (ForgeType::cases() as $type) {
            $binary = $finder->find($type->binary());
            if (null !== $binary) {
                $binaries[$type->value] = $binary;
            }
        }

        $type = self::typeOf($host, $binaries, $knowsHost);
        if (null === $type || !isset($binaries[$type->value])) {
            return null;
        }

        // a GitHub repository is always owner/name; a GitLab one may sit in nested groups
        if (ForgeType::GitHub === $type && 1 !== substr_count($repository, '/')) {
            return null;
        }

        return new Forge($type, $host, $repository, $remote, $binaries[$type->value]);
    }

    /**
     * @return array{string, string}|null the host and the repository path
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);
        if (1 === preg_match('#^(?:https?|ssh|git)://(?:[^@/]+@)?([^:/]+)(?::\d+)?/(.+)$#', $url, $match)
            || 1 === preg_match('#^(?:[^@/]+@)?([^:/]+):(?!/)(.+)$#', $url, $match)) {
            $host = strtolower($match[1]);
            $path = (string) preg_replace('#\.git$#', '', rtrim($match[2], '/'));

            if (1 === preg_match('#^[a-z0-9.-]+$#', $host) && 1 === preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)+$#', $path)
                // `..` would walk the API path of the forge to another owner's, a leading `-` would read as an option
                && 0 === preg_match('#(^|/)(\.\.?|-[^/]*)(/|$)#', $path)) {
                return [$host, $path];
            }
        }

        return null;
    }

    /**
     * @param \Closure(list<string>): ?string $run
     */
    private static function remote(\Closure $run): string
    {
        $branch = trim((string) $run([...Git::PREFIX, 'rev-parse', '--abbrev-ref', 'HEAD']));
        if ('' === $branch || 'HEAD' === $branch) {
            return 'origin';
        }

        $remote = trim((string) $run([...Git::PREFIX, 'config', '--get', 'branch.'.$branch.'.remote']));

        return 1 === preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/-]*$#', $remote) ? $remote : 'origin';
    }

    /**
     * @param array<string, string>                    $binaries
     * @param (\Closure(ForgeType, string): bool)|null $knowsHost
     */
    private static function typeOf(string $host, array $binaries, ?\Closure $knowsHost): ?ForgeType
    {
        if (str_contains($host, 'github')) {
            return ForgeType::GitHub;
        }
        if (str_contains($host, 'gitlab')) {
            return ForgeType::GitLab;
        }

        // a self-hosted instance under a name of its own: the CLI signed in to it tells which it is
        $installed = array_values(array_filter(ForgeType::cases(), static fn (ForgeType $type): bool => isset($binaries[$type->value])));
        if (null === $knowsHost) {
            return self::askTheClis($installed, $host);
        }

        foreach ($installed as $type) {
            if ($knowsHost($type, $host)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Asked together: one CLI that hangs costs its timeout once, not once per forge.
     *
     * @param list<ForgeType> $types
     */
    private static function askTheClis(array $types, string $host): ?ForgeType
    {
        $asked = [];
        foreach ($types as $type) {
            // both print the stored token on success: only its presence is read, the output is dropped
            $argv = match ($type) {
                ForgeType::GitHub => ['gh', 'auth', 'token', '--hostname', $host],
                ForgeType::GitLab => ['glab', 'config', 'get', 'token', '--host', $host],
            };

            $process = new Process($argv, sys_get_temp_dir(), EnvironmentFilter::forProcess(), null, self::TIMEOUT_SECONDS);
            try {
                $process->start();
                $asked[] = [$type, $process];
            } catch (\Throwable) {
            }
        }

        $known = null;
        foreach ($asked as [$type, $process]) {
            try {
                $process->wait();
            } catch (\Throwable) {
                continue;
            }

            if (null === $known && $process->isSuccessful() && '' !== trim($process->getOutput())) {
                $known = $type;
            }
        }

        return $known;
    }
}
