<?php

declare(strict_types=1);

namespace Ada\Cli\Update;

use Ada\Cli\Support\Clock;
use Ada\Cli\Support\StateFile;
use Ada\Cli\Version;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks GitHub for the latest release, at most once a day. The request carries a generic User-Agent
 * and nothing about the user, the machine or the server; any failure means "no news".
 */
final class ReleaseChecker
{
    private const int CACHE_SECONDS = 86400;
    private const float TIMEOUT_SECONDS = 2.0;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly Clock $clock,
        private readonly string $cacheFile,
        private readonly bool $enabled = true,
        private readonly string $currentVersion = Version::TAG,
    ) {
    }

    /**
     * The version to announce, or null: disabled, a development build, nothing newer, or no answer.
     */
    public function availableUpdate(): ?string
    {
        if (!$this->enabled || Version::isDev($this->currentVersion)) {
            return null;
        }

        $cached = $this->readCache();
        if (null === $cached) {
            $latest = $this->fetchLatest();
            $this->writeCache($latest);
        } else {
            $latest = $cached['latest'];
        }

        return null !== $latest && version_compare($latest, $this->currentVersion, '>') ? $latest : null;
    }

    /**
     * The latest published version, asked now (`ada --update`), or null when it cannot be told.
     */
    public function fetchLatest(): ?string
    {
        try {
            $response = $this->client->request('GET', ReleaseSource::LATEST_URL, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'ada-cli'],
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }

            $release = json_decode($response->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!\is_array($release) || !\is_string($release['tag_name'] ?? null) || true === ($release['prerelease'] ?? false) || true === ($release['draft'] ?? false)) {
            return null;
        }

        return ReleaseSource::normalizeTag($release['tag_name']);
    }

    /**
     * @return array{latest: ?string}|null
     */
    private function readCache(): ?array
    {
        $raw = @file_get_contents($this->cacheFile);
        $data = false === $raw ? null : json_decode($raw, true);

        if (!\is_array($data) || !is_numeric($data['checked_at'] ?? null)) {
            return null;
        }

        // a stamp in the future (clock set back) is as stale as an old one
        $age = $this->clock->now() - (float) $data['checked_at'];
        if ($age < 0 || $age >= self::CACHE_SECONDS) {
            return null;
        }

        $latest = \is_string($data['latest'] ?? null) ? ReleaseSource::normalizeTag($data['latest']) : null;

        return ['latest' => $latest];
    }

    private function writeCache(?string $latest): void
    {
        try {
            StateFile::write($this->cacheFile, json_encode(['checked_at' => $this->clock->now(), 'latest' => $latest], \JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // a read-only home must not break startup
        }
    }
}
