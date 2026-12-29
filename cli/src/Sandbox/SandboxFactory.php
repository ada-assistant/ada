<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Ada\Cli\Policy\DenyList;
use Symfony\Component\Process\ExecutableFinder;

final class SandboxFactory
{
    /**
     * @param (\Closure(string): ?string)|null $findExecutable
     * @param list<string>|null                $readable       files of the home directory a command may read; null looks for the user's git ignore file
     */
    public static function detect(?string $os = null, ?string $home = null, ?\Closure $findExecutable = null, bool $readOnly = false, ?array $readable = null): ?Sandbox
    {
        $os ??= \PHP_OS_FAMILY;
        $home ??= (string) getenv('HOME');
        if ('' === $home) {
            return null;
        }
        $home = realpath($home) ?: $home;

        $findExecutable ??= static fn (string $name): ?string => (new ExecutableFinder())->find($name);

        if (null === $readable) {
            $ignore = GitIgnoreFile::locate($home, new DenyList());
            $readable = null === $ignore ? [] : [$ignore];
        }

        return match ($os) {
            'Darwin' => is_executable(SeatbeltSandbox::BINARY) ? new SeatbeltSandbox($home, $readOnly, $readable) : null,
            'Linux' => null !== ($bwrap = $findExecutable('bwrap')) ? new BubblewrapSandbox($bwrap, $home, $readOnly, $readable) : null,
            default => null,
        };
    }
}
