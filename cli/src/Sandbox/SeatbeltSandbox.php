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
        (allow signal (target same-sandbox))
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
        (allow signal (target same-sandbox))
        (allow sysctl-read)
        (allow mach-lookup)
        (allow ipc-posix-shm)
        (allow file-read*)
        (allow file-write* (subpath (param "TMP")) (literal "/dev/null") (literal "/dev/dtracehelper") (regex #"^/dev/tty"))
        SBPL;

    /**
     * @param list<string> $readable files of the home directory a command may read
     */
    public function __construct(private readonly string $home, private readonly bool $readOnly = false, private readonly array $readable = [])
    {
    }

    /**
     * The last matching rule wins: what part of is given back is denied first, the rest last.
     *
     * @param array{softened: list<string>, templates: list<string>, hard: list<string>} $rules
     */
    private function profile(bool $network, array $rules, bool $gitConfigReadable, bool $cache = false): string
    {
        // SBPL refuses a regex literal past ~1 KiB: better no shell than a silently dropped rule
        foreach (array_merge(...array_values($rules)) as $regex) {
            if (\strlen($regex) > self::MAX_REGEX_LENGTH) {
                throw new SandboxException('The workspace path is too long to protect its sensitive files; run from a shallower directory or with --no-sandbox.');
            }
        }

        $regexes = static fn (array $list): string => implode(' ', array_map(static fn (string $regex): string => '#"'.$regex.'"', $list));
        $toolchains = implode(' ', array_map(
            static fn (string $directory): string => \sprintf('(allow file-read* (subpath (string-append (param "HOME") "/%s")))', $directory),
            self::HOME_TOOLCHAIN_DIRECTORIES,
        ));
        foreach ($this->readable as $file) {
            $toolchains .= \sprintf(' (allow file-read* (literal "%s"))', addcslashes($file, '"\\'));
        }

        $base = $this->readOnly ? self::PROFILE_READ_ONLY : \sprintf(self::PROFILE, $toolchains);

        $givenBack = [
            // the models of a `.env` hold no secret; nothing is writable in a read-only session
            \sprintf('(allow file-read*%s (regex %s))', $this->readOnly ? '' : ' file-write*', $regexes($rules['templates'])),
            // git reads its exclude and attributes files on every status: they name no program
            '(allow file-read* (subpath (string-append (param "ROOT") "/.git/info")))',
        ];
        if ($gitConfigReadable) {
            // git stops at a config it may not open: readable when it holds no credential, never writable
            $givenBack[] = '(allow file-read* (literal (string-append (param "ROOT") "/.git/config")))';
        }

        return implode("\n", [
            $base,
            // before the denials: nothing of the deny list is given back by it
            // writable inside, never replaced itself: as a link it would open what it points at to the next command
            ...($cache ? ['(allow file-read* file-write* (subpath (param "CACHE")))', '(deny file-write-unlink (literal (param "CACHE")))'] : []),
            \sprintf('(deny file-read* file-write* (regex %s))', $regexes($rules['softened'])),
            ...$givenBack,
            \sprintf('(deny file-read* file-write* (regex %s))', $regexes($rules['hard'])),
            // the rules above name paths: renamed, the directory would take its config and hooks out of their reach
            ...($this->readOnly ? [] : ['(deny file-write-unlink (literal (string-append (param "ROOT") "/.git")))']),
        ]).($network && !$this->readOnly ? "\n(allow network*)" : '');
    }

    public function name(): string
    {
        return 'seatbelt';
    }

    public function wrap(string $command, string $root, string $tmp, bool $network, DenyList $denyList, ?string $cache = null): array
    {
        $cache = $this->readOnly ? null : $cache;

        return [
            self::BINARY,
            '-p', $this->profile($network, $denyList->sandboxRules($root), DenyList::holdsNoCredential($root.'/.git/config'), null !== $cache),
            '-D', 'ROOT='.$root,
            '-D', 'HOME='.$this->home,
            '-D', 'TMP='.$tmp,
            ...(null === $cache ? [] : ['-D', 'CACHE='.$cache]),
            '/bin/sh', '-c', $command,
        ];
    }
}
