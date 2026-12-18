<?php

declare(strict_types=1);

namespace Ada\Cli\Update;

use Ada\Cli\Version;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * `ada --update`: replaces this very executable with the latest release. The artifact comes from the
 * fixed GitHub repository (never from the Ada server), its SHA-256 must match the release's
 * SHA256SUMS, and the swap is a rename in the target's own directory. It never escalates privileges and
 * never installs an older version.
 */
final class SelfUpdater
{
    private const int MAX_BYTES = 256 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ReleaseChecker $releases,
        private readonly string $target,
        private readonly Runtime $runtime,
        private readonly string $os,
        private readonly string $arch,
        private readonly string $currentVersion = Version::TAG,
    ) {
    }

    public static function fromRuntime(HttpClientInterface $client, ReleaseChecker $releases): self
    {
        $path = \Phar::running(false);

        return new self($client, $releases, '' === $path ? '' : (realpath($path) ?: $path), Runtime::detect(), \PHP_OS_FAMILY, self::normalizeArch(php_uname('m')));
    }

    public function update(): UpdateResult
    {
        if (Version::isDev($this->currentVersion)) {
            return new UpdateResult(false, 'This is a development build: it cannot update itself.');
        }

        if (Runtime::Source === $this->runtime) {
            return new UpdateResult(false, 'ada is running from a source checkout: update it with git.');
        }

        if (self::isHomebrew($this->target)) {
            return new UpdateResult(false, 'ada was installed by Homebrew: run `brew upgrade ada`.');
        }

        $artifact = $this->artifact();
        if (null === $artifact) {
            return new UpdateResult(false, \sprintf('There is no build of ada for %s on %s.', $this->arch, $this->os));
        }

        $latest = $this->releases->fetchLatest();
        if (null === $latest) {
            return new UpdateResult(false, 'Cannot reach the latest release on GitHub. Try again later, or reinstall with the install script.');
        }

        if (!version_compare($latest, $this->currentVersion, '>')) {
            return new UpdateResult(true, \sprintf('ada %s is already up to date.', $this->currentVersion));
        }

        $directory = \dirname($this->target);
        if (!is_dir($directory) || !is_writable($directory)) {
            return new UpdateResult(false, \sprintf('Cannot write to %s: run ada --update as the user who owns it, or reinstall with the install script. ada never asks for elevated privileges.', $directory));
        }

        $base = ReleaseSource::downloadBase($latest);
        $expected = $this->expectedHash($base, $artifact);
        if (null === $expected) {
            return new UpdateResult(false, \sprintf('%s is not listed in the SHA256SUMS of ada %s: nothing was changed.', $artifact, $latest));
        }

        $temporary = tempnam($directory, '.ada-update-');
        if (false === $temporary) {
            return new UpdateResult(false, \sprintf('Cannot create a temporary file in %s.', $directory));
        }

        try {
            if (!$this->download($base.'/'.$artifact, $temporary)) {
                return new UpdateResult(false, \sprintf('Cannot download %s: nothing was changed.', $artifact));
            }

            if (!hash_equals($expected, (string) hash_file('sha256', $temporary))) {
                return new UpdateResult(false, \sprintf('The checksum of %s does not match SHA256SUMS: nothing was changed.', $artifact));
            }

            // built before the swap: a phar loads classes lazily from its own path, which now holds the new archive
            $updated = new UpdateResult(true, \sprintf('Updated ada %s → %s.', $this->currentVersion, $latest));

            if (!chmod($temporary, 0o755) || !rename($temporary, $this->target)) {
                return new UpdateResult(false, \sprintf('Cannot replace %s: nothing was changed.', $this->target));
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return $updated;
    }

    private function artifact(): ?string
    {
        $os = ['Darwin' => 'macos', 'Linux' => 'linux'][$this->os] ?? null;

        if (Runtime::Phar === $this->runtime) {
            return 'ada.phar';
        }

        return null === $os || !\in_array($this->arch, ['x86_64', 'aarch64'], true) ? null : \sprintf('ada-%s-%s', $os, $this->arch);
    }

    private static function normalizeArch(string $machine): string
    {
        return match (strtolower($machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'arm64', 'aarch64' => 'aarch64',
            default => $machine,
        };
    }

    private static function isHomebrew(string $path): bool
    {
        return str_contains($path, '/Cellar/') || str_starts_with($path, '/opt/homebrew/') || str_starts_with($path, '/home/linuxbrew/');
    }

    private function expectedHash(string $base, string $artifact): ?string
    {
        try {
            $response = $this->client->request('GET', $base.'/SHA256SUMS', ['timeout' => 10, 'max_duration' => 30]);
            if (200 !== $response->getStatusCode() || !str_starts_with((string) $response->getInfo('url'), 'https://')) {
                return null;
            }

            $sums = $response->getContent();
        } catch (\Throwable) {
            return null;
        }

        foreach (preg_split('/\R/', $sums) ?: [] as $line) {
            if (1 === preg_match('/^([0-9a-f]{64}) [ *]?(\S+)$/', trim($line), $m) && $m[2] === $artifact) {
                return $m[1];
            }
        }

        return null;
    }

    private function download(string $url, string $path): bool
    {
        $handle = fopen($path, 'w');
        if (false === $handle) {
            return false;
        }

        try {
            $response = $this->client->request('GET', $url, ['timeout' => 30, 'max_duration' => 600]);
            if (200 !== $response->getStatusCode() || !str_starts_with((string) $response->getInfo('url'), 'https://')) {
                return false;
            }

            $size = 0;
            foreach ($this->client->stream($response) as $chunk) {
                $size += \strlen($chunk->getContent());
                if ($size > self::MAX_BYTES || false === fwrite($handle, $chunk->getContent())) {
                    return false;
                }
            }
        } catch (\Throwable) {
            return false;
        } finally {
            fclose($handle);
        }

        return $size > 0;
    }
}
