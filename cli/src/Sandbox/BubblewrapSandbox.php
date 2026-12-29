<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;

/**
 * Linux `bwrap`: the filesystem is read-only except the workspace and the private temporary
 * directory, the home directory is hidden behind an empty tmpfs (the workspace is bound back on
 * top), and the network namespace is unshared unless the approved call asked for it.
 */
final class BubblewrapSandbox implements Sandbox
{
    /** cap on the entries scanned under the working directory to mask what the deny list protects */
    private const int MAX_SCANNED_ENTRIES = 200_000;

    /**
     * @param list<string> $readable files of the home directory a command may read
     */
    public function __construct(private readonly string $binary, private readonly string $home, private readonly bool $readOnly = false, private readonly array $readable = [])
    {
    }

    public function name(): string
    {
        return 'bubblewrap';
    }

    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList, ?string $cache = null): array
    {
        if ($this->readOnly) {
            return $this->wrapReadOnly($command, $tmp, $denyList);
        }

        $toolchains = [];
        foreach (self::HOME_TOOLCHAIN_DIRECTORIES as $directory) {
            array_push($toolchains, '--ro-bind-try', $this->home.'/'.$directory, $this->home.'/'.$directory);
        }
        foreach ($this->readable as $file) {
            array_push($toolchains, '--ro-bind-try', $file, $file);
        }

        $masked = $denyList->existingMatches($root) ?? throw new SandboxException('This workspace is too large to mask its protected files; run with --no-sandbox or from a smaller root.');
        $masks = [];
        foreach ($masked as $path) {
            // git loses its remotes and identity with an emptied config: kept readable when it holds no credential
            $source = $path === $root.'/.git/config' && DenyList::holdsNoCredential($path) ? $path : '/dev/null';
            $mask = match (true) {
                // its exclude and attributes files name no program: read-only, not hidden
                $path === $root.'/.git/info' => ['--ro-bind', $path, $path],
                is_dir($path) => ['--tmpfs', $path],
                default => ['--ro-bind', $source, $path],
            };
            array_push($masks, ...$mask);
        }

        $argv = [
            $this->binary,
            '--die-with-parent', '--new-session', '--unshare-pid',
            '--ro-bind', '/', '/',
            '--dev', '/dev',
            '--proc', '/proc',
            '--tmpfs', '/tmp',
            '--tmpfs', $this->home,
            ...$toolchains,
            // before the workspace, which may itself sit under it and must keep its masks
            ...(null === $cache ? [] : ['--bind', $cache, $cache]),
            '--bind', $root, $root,
            '--bind', $tmp, $tmp,
            // a mount point cannot be renamed: the masks below name paths, which a moved directory would leave behind
            ...(is_dir($root.'/.git') && !is_link($root.'/.git') ? ['--bind', $root.'/.git', $root.'/.git'] : []),
            ...$masks,
        ];

        if (!$network) {
            $argv[] = '--unshare-net';
        }

        return [...$argv, '/bin/sh', '-c', $command];
    }

    /**
     * Everything read-only, the home directory included; only the private temporary directory is
     * writable. The deny list is enforced by masking: the entries at a fixed place (home, `/etc`),
     * and what sits under the working directory. A working directory too large to scan has no shell,
     * rather than one that could read a secret.
     *
     * @return non-empty-list<string>
     */
    private function wrapReadOnly(string $command, string $tmp, DenyList $denyList): array
    {
        $masked = [];
        foreach ($denyList->patterns() as $pattern) {
            $name = rtrim($pattern, '/');
            if (1 === preg_match('/[*?\[]/', $name)) {
                continue;
            }
            foreach ([$this->home.'/'.$name, '/'.$name] as $path) {
                if (file_exists($path)) {
                    $masked[$path] = true;
                }
            }
        }

        $cwd = getcwd();
        if (false !== $cwd) {
            $found = $denyList->existingMatches($cwd, self::MAX_SCANNED_ENTRIES) ?? throw new SandboxException('This directory is too large to mask its protected files; run from a smaller directory, or use the file tools only.');
            foreach ($found as $path) {
                $masked[$path] = true;
            }
        }

        $masks = [];
        foreach (array_keys($masked) as $path) {
            array_push($masks, ...(is_dir($path) ? ['--tmpfs', $path] : ['--ro-bind', '/dev/null', $path]));
        }

        return [
            $this->binary,
            '--die-with-parent', '--new-session', '--unshare-pid', '--unshare-net',
            '--ro-bind', '/', '/',
            '--dev', '/dev',
            '--proc', '/proc',
            '--bind', $tmp, $tmp,
            ...$masks,
            '/bin/sh', '-c', $command,
        ];
    }
}
