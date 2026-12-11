<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Config;

use Ada\Cli\Config\SettingKey;
use PHPUnit\Framework\TestCase;

final class SettingKeyTest extends TestCase
{
    public function testEveryDefaultValueIsAmongItsOwnChoices(): void
    {
        foreach (SettingKey::cases() as $key) {
            self::assertContains($key->defaultValue(), $key->choices());
        }
    }

    public function testEveryKeyHasALabelAndADescription(): void
    {
        foreach (SettingKey::cases() as $key) {
            self::assertNotSame('', $key->label());
            self::assertNotSame('', $key->description());
        }
    }

    public function testTheUpdateCheckIsOnByDefault(): void
    {
        self::assertSame('on', SettingKey::UpdateCheck->defaultValue());
    }

    public function testOnlyReadOnlyAppliesAtNextLaunch(): void
    {
        foreach (SettingKey::cases() as $key) {
            self::assertSame(SettingKey::ReadOnly === $key, $key->appliesAtNextLaunch());
        }
    }
}
