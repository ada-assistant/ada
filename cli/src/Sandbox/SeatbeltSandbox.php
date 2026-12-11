<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;

/**
 * macOS `sandbox-exec`. Paths reach the profile as `-D` parameters, never interpolated in it, so a
 * path cannot inject a rule. Later rules win in SBPL: the home directory is denied after the
 * blanket read, then the workspace (possibly inside it) is allowed back.
 */
final class SeatbeltSandbox implements Sandbox
{
    public const string BINARY = '/usr/bin/sandbox-exec';

    private const int MAX_REGEX_LENGTH = 1000;

    private const string PROFILE = <<<'SBPL'
        (version 1)
        (deny default)
        (allow process-exec*)
        (allow process-fork)
        (allow signal (target self))
        (allow sysctl-read)
        (allow mach-lookup)
        (allow ipc-posix-shm)
        (allow file-read*)
        (deny file-read* (subpath (param "HOME")))
        (allow file-read* (subpath (param "ROOT")) (subpath (param "TMP")))
        (allow file-read* (literal (string-append (param "HOME") "/.gitconfig")))
        %s
        (allow file-write* (subpath (param "ROOT")) (subpath (param "TMP")) (literal "/dev/null") (literal "/dev/dtracehelper") (regex #"^/dev/tty"))
        SBPL;

    // `--read-only`: the whole disk is readable (the deny list below still wins), the only place a
    // command can write is its private temporary directory, which is deleted with it
    private const string PROFILE_READ_ONLY = <<<'SBPL'
        (version 1)
        (deny default)
        (allow process-exec*)
        (allow process-fork)
        (allow signal (target self))
        (allow sysctl-read)
        (allow mach-lookup)
        (allow ipc-posix-shm)
        (allow file-read*)
        (allow file-write* (subpath (param "TMP")) (literal "/dev/null") (literal "/dev/dtracehelper") (regex #"^/dev/tty"))
        SBPL;

    public function __construct(private readonly string $home, private readonly bool $readOnly = false)
    {
    }

    /**
     * @param list<string> $deniedRegexes
     */
    private function profile(bool $network, array $deniedRegexes): string
    {
        // SBPL refuses a regex literal past ~1 KiB: better no shell than a silently dropped rule
        foreach ($deniedRegexes as $regex) {
            if (\strlen($regex) > self::MAX_REGEX_LENGTH) {
                throw new SandboxException('The workspace path is too long to protect its sensitive files; run from a shallower directory or with --no-sandbox.');
            }
        }

        $denied = implode(' ', array_map(static fn (string $regex): string => '#"'.$regex.'"', $deniedRegexes));
        $toolchains = implode(' ', array_map(
            static fn (string $directory): string => \sprintf('(allow file-read* (subpath (string-append (param "HOME") "/%s")))', $directory),
            self::HOME_TOOLCHAIN_DIRECTORIES,
        ));

        $base = $this->readOnly ? self::PROFILE_READ_ONLY : \sprintf(self::PROFILE, $toolchains);

        return $base.\sprintf("\n(deny file-read* file-write* (regex %s))", $denied).($network && !$this->readOnly ? "\n(allow network*)" : '');
    }

    public function name(): string
    {
        return 'seatbelt';
    }

    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList): array
    {
        return [
            self::BINARY,
            '-p', $this->profile($network, $denyList->sandboxRegexes($root)),
            '-D', 'ROOT='.$root,
            '-D', 'HOME='.$this->home,
            '-D', 'TMP='.$tmp,
            '/bin/sh', '-c', $command,
        ];
    }
}
