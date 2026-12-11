<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * The single filesystem perimeter for this process — one root, resolved once at startup Refuses `$HOME` or the filesystem root itself unless `--allow-home` is passed, so
 * `ada` launched by mistake outside a project directory does not hand the model the whole home
 * directory. Two further refusals are never bypassable, `--allow-home` included: a root planted
 * directly inside a denied credential directory (`--root ~/.ssh`, `--root ~/.aws`) — matching a
 * `DenyList`'s own directory-style patterns would otherwise expose everything under it, since
 * DenyList::matches() only ever judges a path *relative to* the root — and a root that is a whole
 * OS directory rather than a project inside one.
 */
final readonly class Workspace
{
    /** @var list<string> */
    private const array SYSTEM_DIRECTORIES = [
        '/etc', '/var', '/usr', '/bin', '/sbin', '/opt', '/system', '/library', '/users', '/home',
        '/root', '/proc', '/sys', '/dev',
        // macOS symlinks /etc, /var and /tmp into /private — realpath() resolves through them
        '/private/etc', '/private/var', '/private/tmp',
    ];

    /**
     * `$root` is the perimeter every path must sit in (and the base the deny list judges paths
     * against); `$base` is the working directory relative paths resolve from. They are the same
     * directory, except in a read-only workspace where the perimeter is the whole filesystem.
     */
    private function __construct(public string $root, public string $base, public bool $readOnly = false)
    {
    }

    /**
     * The perimeter of `--read-only`: anything can be read, nothing written. `$path` is only the
     * working directory. The deny list still applies everywhere, and a working directory planted in
     * a denied credential directory is refused as it is for a normal root.
     */
    public static function openReadOnly(string $path, ?DenyList $denyList = null): self
    {
        $real = realpath($path);
        if (false === $real || !is_dir($real)) {
            throw new PolicyException(\sprintf('"%s" is not a directory.', $path));
        }

        $base = rtrim($real, '/') ?: '/';
        if (null !== $denyList && $denyList->matchesAsRoot($base)) {
            throw new PolicyException(\sprintf('Refusing to run in "%s" — that directory is on the credential deny list.', $real));
        }

        return new self('/', $base, readOnly: true);
    }

    public static function open(string $path, bool $allowHome = false, ?DenyList $denyList = null): self
    {
        $real = realpath($path);
        if (false === $real || !is_dir($real)) {
            throw new PolicyException(\sprintf('"%s" is not a directory.', $path));
        }

        $normalized = rtrim($real, '/') ?: '/';

        if (self::isSystemDirectory($normalized)) {
            throw new PolicyException(\sprintf('Refusing to run rooted at "%s" — that is a whole system directory, not a project. Start ada inside a project directory.', $real));
        }

        if (null !== $denyList && $denyList->matchesAsRoot($normalized)) {
            throw new PolicyException(\sprintf('Refusing to run rooted at "%s" — that directory is on the credential deny list.', $real));
        }

        if (!$allowHome && self::isHomeOrFilesystemRoot($real)) {
            throw new PolicyException(\sprintf('Refusing to run rooted at "%s" — start ada inside your project directory, or pass --allow-home.', $real));
        }

        return new self($normalized, $normalized);
    }

    private static function isSystemDirectory(string $normalized): bool
    {
        return \in_array(strtolower($normalized), self::SYSTEM_DIRECTORIES, true);
    }

    private static function isHomeOrFilesystemRoot(string $real): bool
    {
        $normalized = rtrim($real, '/');

        if ('' === $normalized) {
            return true;
        }

        // $HOME as the user typed it may be a symlink (or differently cased); $real is resolved
        $home = getenv('HOME') ?: null;
        $resolvedHome = \is_string($home) ? realpath($home) : false;
        $normalizedHome = false === $resolvedHome ? (\is_string($home) ? rtrim($home, '/') : null) : rtrim($resolvedHome, '/');

        return null !== $normalizedHome && $normalized === $normalizedHome;
    }
}
