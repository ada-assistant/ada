<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Config;

use Ada\Cli\Config\SettingKey;
use Ada\Cli\Config\Settings;
use Ada\Cli\Config\SettingsStore;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

final class SettingsStoreTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/ada-cli-settings-'.bin2hex(random_bytes(4)).'.json';
    }

    #[After]
    protected function cleanup(): void
    {
        @unlink($this->path);
    }

    public function testLoadingAMissingFileReturnsDefaults(): void
    {
        $settings = (new SettingsStore($this->path))->load();

        self::assertSame(Settings::defaults()->toArray(), $settings->toArray());
    }

    public function testLoadingMalformedJsonReturnsDefaults(): void
    {
        file_put_contents($this->path, '{not json');

        $settings = (new SettingsStore($this->path))->load();

        self::assertSame(Settings::defaults()->toArray(), $settings->toArray());
    }

    public function testAnUnknownKeyIsIgnored(): void
    {
        file_put_contents($this->path, json_encode(['notifications' => 'off', 'made_up_key' => 'value'], \JSON_THROW_ON_ERROR));

        $settings = (new SettingsStore($this->path))->load();

        self::assertSame('off', $settings->notifications());
    }

    public function testTheFormerOnValueOfNotificationsReadsAsAll(): void
    {
        file_put_contents($this->path, json_encode(['notifications' => 'on'], \JSON_THROW_ON_ERROR));

        self::assertSame('all', (new SettingsStore($this->path))->load()->notifications());
    }

    public function testAValueOutsideTheAllowedChoicesIsIgnored(): void
    {
        file_put_contents($this->path, json_encode(['input_lines' => '999'], \JSON_THROW_ON_ERROR));

        $settings = (new SettingsStore($this->path))->load();

        self::assertSame(SettingKey::InputLines->defaultValue(), $settings->get(SettingKey::InputLines));
    }

    public function testSaveThenLoadRoundTrips(): void
    {
        $store = new SettingsStore($this->path);
        $settings = Settings::defaults();
        $settings->set(SettingKey::Notifications, 'off');
        $settings->set(SettingKey::InputLines, '10');

        $store->save($settings);
        $reloaded = $store->load();

        self::assertSame('off', $reloaded->notifications());
        self::assertSame(10, $reloaded->inputLines());
    }

    public function testTheFileIsCreatedWithRestrictivePermissions(): void
    {
        (new SettingsStore($this->path))->save(Settings::defaults());

        self::assertSame('0600', substr(\sprintf('%o', fileperms($this->path)), -4));
    }

    /**
     * default_tier is a dynamic, per-server name: any non-empty string must load, unlike the
     * SettingKey values which are only ever accepted from their own choices().
     */
    public function testAnyNonEmptyDefaultTierLoads(): void
    {
        file_put_contents($this->path, json_encode(['default_tier' => 'expert'], \JSON_THROW_ON_ERROR));

        $settings = (new SettingsStore($this->path))->load();

        self::assertSame('expert', $settings->defaultTier());
    }

    public function testAMissingDefaultTierIsNull(): void
    {
        $settings = (new SettingsStore($this->path))->load();

        self::assertNull($settings->defaultTier());
    }

    public function testSavingPreservesAnExistingDefaultTier(): void
    {
        $store = new SettingsStore($this->path);
        $settings = $store->load();
        $settings->setDefaultTier('expert');
        $store->save($settings);

        $settings->set(SettingKey::Notifications, 'off');
        $store->save($settings);

        self::assertSame('expert', $store->load()->defaultTier());
    }
}
