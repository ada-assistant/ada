<?php

declare(strict_types=1);

namespace Ada\Cli\Config;

use Ada\Cli\Support\StateFile;
use Ada\Cli\Support\XdgPaths;

/**
 * `~/.config/ada/config.json` — every value the `/config` panel can change, written by the app,
 * `default_tier` (see Settings) included. Deliberately a separate file from
 * Policy\PolicyConfig's `policy.json`: that one is hand-edited and never written by ada itself, an
 * invariant this store must not blur for the values it does own.
 */
final class SettingsStore
{
    public function __construct(private readonly ?string $pathOverride = null)
    {
    }

    public function load(): Settings
    {
        $path = $this->path();
        if (!is_file($path)) {
            return Settings::defaults();
        }

        $raw = file_get_contents($path);
        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($decoded)) {
            return Settings::defaults();
        }

        $settings = Settings::defaults();
        foreach (SettingKey::cases() as $key) {
            $value = $decoded[$key->value] ?? null;
            // the two-valued setting of earlier versions
            if (SettingKey::Notifications === $key && 'on' === $value) {
                $value = 'all';
            }
            if (\is_string($value) && \in_array($value, $key->choices(), true)) {
                $settings->set($key, $value);
            }
        }

        $defaultTier = $decoded['default_tier'] ?? null;
        if (\is_string($defaultTier) && '' !== $defaultTier) {
            $settings->setDefaultTier($defaultTier);
        }

        return $settings;
    }

    /**
     * @throws \JsonException
     */
    public function save(Settings $settings): void
    {
        $payload = $settings->toArray();
        if (null !== $settings->defaultTier()) {
            $payload['default_tier'] = $settings->defaultTier();
        }

        StateFile::write($this->path(), json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    private function path(): string
    {
        return $this->pathOverride ?? XdgPaths::configDir().'/config.json';
    }
}
