<?php

declare(strict_types=1);

namespace Ada\Cli\Config;

/**
 * Mutable holder for the values SettingKey declares — read live by ChatScreen/AuditLog, written
 * by SettingsStore. Never throws: an unknown key or an out-of-range value never reaches this
 * class — SettingsStore filters both on load, and Tui\ChatScreen's settings panel only ever
 * offers a SettingKey::choices() value.
 *
 * $defaultTier sits outside SettingKey on purpose: valid tier names are a dynamic, per-server list
 * (GET /api/cli/tiers), not a fixed set SettingsStore can validate against SettingKey::choices().
 * The `/config` panel offers the server's tiers (Tui\Settings\SettingsController), and the value
 * is passed through exactly like a `/model` pick, which the server self-corrects the same way
 * when the name is unknown.
 */
final class Settings
{
    /**
     * @param array<string, string> $values keyed by SettingKey::value
     */
    public function __construct(
        private array $values = [],
        private ?string $defaultTier = null,
    ) {
    }

    public static function defaults(): self
    {
        $values = [];
        foreach (SettingKey::cases() as $key) {
            $values[$key->value] = $key->defaultValue();
        }

        return new self($values);
    }

    public function get(SettingKey $key): string
    {
        return $this->values[$key->value] ?? $key->defaultValue();
    }

    public function set(SettingKey $key, string $value): void
    {
        $this->values[$key->value] = $value;
    }

    /**
     * @return 'all'|'prompts'|'off'
     */
    public function notifications(): string
    {
        return match ($this->get(SettingKey::Notifications)) {
            'off' => 'off',
            'prompts' => 'prompts',
            default => 'all',
        };
    }

    public function bellEnabled(): bool
    {
        return 'on' === $this->get(SettingKey::Bell);
    }

    public function auditLogEnabled(): bool
    {
        return 'on' === $this->get(SettingKey::AuditLog);
    }

    public function updateCheckEnabled(): bool
    {
        return 'on' === $this->get(SettingKey::UpdateCheck);
    }

    public function inputLines(): int
    {
        return (int) $this->get(SettingKey::InputLines);
    }

    public function readOnly(): bool
    {
        return 'on' === $this->get(SettingKey::ReadOnly);
    }

    public function blockToolsOnPublicTier(): bool
    {
        return 'on' === $this->get(SettingKey::BlockToolsOnPublicTier);
    }

    public function defaultTier(): ?string
    {
        return $this->defaultTier;
    }

    public function setDefaultTier(?string $tier): void
    {
        $this->defaultTier = $tier;
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->values;
    }
}
