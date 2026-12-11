<?php

declare(strict_types=1);

namespace Ada\Cli\Auth;

use Symfony\Component\Process\Process;

/**
 * A stable per-machine identifier, used as part of the key that encrypts the local credentials
 * file. Not a strong secret — readable by any process running as the same OS user — only meant
 * to stop a bare copy of the file, or a fortuitous plaintext read, from being useful on its own.
 *
 * Falls back to a self-generated id, persisted next to the credentials file, when the OS exposes
 * none of the usual sources — observed on minimal/container Linux images with no systemd/dbus
 * (no /etc/machine-id, no /var/lib/dbus/machine-id). This keeps logging in working everywhere
 * rather than failing outright on a platform detail the CLI does not otherwise depend on.
 */
final class MachineIdResolver
{
    public function resolve(): string
    {
        $id = match (\PHP_OS_FAMILY) {
            'Darwin' => $this->macOsPlatformUuid(),
            'Linux' => $this->linuxMachineId(),
            default => null,
        };

        $id ??= $this->selfGeneratedId();

        return $id.'|'.(get_current_user() ?: 'unknown');
    }

    private function macOsPlatformUuid(): ?string
    {
        $process = new Process(['ioreg', '-rd1', '-c', 'IOPlatformExpertDevice']);
        $process->run();

        if (!$process->isSuccessful()) {
            return null;
        }

        if (1 === preg_match('/"IOPlatformUUID"\s*=\s*"([^"]+)"/', $process->getOutput(), $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function linuxMachineId(): ?string
    {
        foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $path) {
            $id = @file_get_contents($path);
            if (\is_string($id) && '' !== trim($id)) {
                return trim($id);
            }
        }

        return null;
    }

    private function selfGeneratedId(): string
    {
        $path = $this->configDir().\DIRECTORY_SEPARATOR.'machine-id';

        $existing = @file_get_contents($path);
        if (\is_string($existing) && '' !== trim($existing)) {
            return trim($existing);
        }

        $dir = \dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $id = bin2hex(random_bytes(16));
        file_put_contents($path, $id);
        @chmod($path, 0600);

        return $id;
    }

    private function configDir(): string
    {
        $xdgConfigHome = getenv('XDG_CONFIG_HOME');

        return (\is_string($xdgConfigHome) && '' !== $xdgConfigHome ? $xdgConfigHome : \sprintf('%s/.config', getenv('HOME') ?: '')).'/ada';
    }
}
