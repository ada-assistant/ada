<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Settings;

use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Config\SettingKey;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use Ada\Cli\Tui\Screen\ChatLayout;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Widget\SettingItem;

/**
 * `/config`: the settings panel takes over the whole screen, transcript included, unlike the
 * overlay prompts above the input. Every change is applied and saved as it is made.
 */
final class SettingsController
{
    private const DEFAULT_TIER = 'default_tier';
    private const SERVER_DEFAULT = '(server default)';

    private bool $open = false;

    /**
     * @param \Closure(string): void $onSaveFailed shows the failure where it survives closing the panel
     * @param \Closure(): void       $onClosed
     */
    public function __construct(
        private readonly ChatLayout $layout,
        private readonly Settings $settings,
        private readonly SettingsStore $store,
        private readonly \Closure $onSaveFailed,
        private readonly \Closure $onClosed,
    ) {
        $this->layout->settingsList->onChange($this->onChange(...));
    }

    /**
     * @param list<Tier>|null $tiers the server's tiers; null when they could not be loaded, which
     *                               leaves the default tier shown but not cyclable
     *
     * @return list<SettingItem>
     */
    public static function items(Settings $settings, ?array $tiers = null): array
    {
        $current = $settings->defaultTier() ?? self::SERVER_DEFAULT;
        $choices = null === $tiers ? [] : [self::SERVER_DEFAULT, ...array_map(static fn (Tier $tier): string => $tier->name, $tiers)];
        // a tier the server no longer offers stays visible so that it can be cycled away from
        if ([] !== $choices && !\in_array($current, $choices, true)) {
            $choices[] = $current;
        }

        return [
            new SettingItem(
                id: self::DEFAULT_TIER,
                label: 'Default tier',
                currentValue: $current,
                description: 'Tier of new conversations; /model overrides it for the current one',
                values: $choices,
            ),
            ...array_map(
                static fn (SettingKey $key): SettingItem => new SettingItem(
                    id: $key->value,
                    label: $key->label(),
                    currentValue: $settings->get($key),
                    description: $key->description(),
                    values: $key->choices(),
                ),
                SettingKey::cases(),
            ),
        ];
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * @param list<Tier>|null $tiers
     */
    public function open(?array $tiers): void
    {
        $this->open = true;
        $this->layout->settingsList->setItems(self::items($this->settings, $tiers));
        $this->layout->setSettingsNotice(null === $tiers ? '_The tiers could not be loaded: the default tier cannot be changed now._' : null);
        $this->layout->showSettings(true);
        $this->layout->focusSettings();
    }

    public function close(): void
    {
        $this->open = false;
        $this->layout->showSettings(false);
        $this->layout->focusInput();
        ($this->onClosed)();
    }

    private function onChange(string $id, string $value): void
    {
        if (self::DEFAULT_TIER === $id) {
            $this->settings->setDefaultTier(self::SERVER_DEFAULT === $value ? null : $value);
        } else {
            $key = SettingKey::from($id);
            $this->settings->set($key, $value);

            if (SettingKey::InputLines === $key) {
                $this->layout->setInputMaxLines($this->settings->inputLines());
            }
        }

        try {
            $this->store->save($this->settings);
        } catch (\Throwable $e) {
            // the status line lives inside the chat view, hidden while the panel is open — surface
            // the failure inside the panel itself as well
            $this->layout->setSettingsNotice('_Could not save settings: '.TerminalText::sanitize($e->getMessage()).'_');
            ($this->onSaveFailed)('✗ Could not save settings: '.$e->getMessage());
        }
    }
}
