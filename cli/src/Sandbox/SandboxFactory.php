<?php

declare(strict_types=1);

namespace Ada\Cli\Sandbox;

use Symfony\Component\Process\ExecutableFinder;

final class SandboxFactory
{
    /**
     * @param (\Closure(string): ?string)|null $findExecutable
     */
    public static function detect(?string $os = null, ?string $home = null, ?\Closure $findExecutable = null, bool $readOnly = false): ?Sandbox
    {
        $os ??= \PHP_OS_FAMILY;
        $home ??= (string) getenv('HOME');
        if ('' === $home) {
            return null;
        }
        $home = realpath($home) ?: $home;

        $findExecutable ??= static fn (string $name): ?string => (new ExecutableFinder())->find($name);

        return match ($os) {
            'Darwin' => is_executable(SeatbeltSandbox::BINARY) ? new SeatbeltSandbox($home, $readOnly) : null,
            'Linux' => null !== ($bwrap = $findExecutable('bwrap')) ? new BubblewrapSandbox($bwrap, $home, $readOnly) : null,
            default => null,
        };
    }
}
