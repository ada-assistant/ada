<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Channel;

use App\Channel\ChannelRegistry;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Enum\PrivacyLevel;
use App\Tests\Double\FakeChannel;
use PHPUnit\Framework\TestCase;

final class ChannelRegistryTest extends TestCase
{
    public function testAPlatformNobodyConfiguredIsNeverHandedOut(): void
    {
        $registry = $this->registry([]);

        self::assertFalse($registry->isActive(FakeChannel::NAME));
        self::assertNull($registry->adapter(FakeChannel::NAME));
        self::assertNull($registry->gateway(FakeChannel::NAME));
        self::assertNull($registry->webhook(FakeChannel::NAME));
        self::assertSame([], $registry->gatewayNames());
    }

    public function testAConfiguredPlatformBringsItsThreeContracts(): void
    {
        $registry = $this->registry([FakeChannel::NAME]);

        self::assertInstanceOf(FakeChannel::class, $registry->adapter(FakeChannel::NAME));
        self::assertInstanceOf(FakeChannel::class, $registry->gateway(FakeChannel::NAME));
        self::assertInstanceOf(FakeChannel::class, $registry->webhook(FakeChannel::NAME));
        self::assertSame([FakeChannel::NAME], $registry->gatewayNames());
        self::assertSame([], $registry->unknownNames());
    }

    public function testAConfiguredNameNoPlatformAnswersToIsReported(): void
    {
        $registry = $this->registry([FakeChannel::NAME, 'matermost']);

        self::assertSame(['matermost'], $registry->unknownNames());
        self::assertNull($registry->adapter('matermost'));
    }

    /**
     * @param list<string> $configured
     */
    private function registry(array $configured): ChannelRegistry
    {
        $settings = $this->createStub(ChannelSettingsProvider::class);
        $all = array_combine($configured, array_map(static fn (string $name): ChannelSettings => new ChannelSettings($name, PrivacyLevel::PUBLIC), $configured));
        $settings->method('all')->willReturn($all);
        $settings->method('for')->willReturnCallback(static fn (string $name): ?ChannelSettings => $all[$name] ?? null);
        $fake = new FakeChannel();

        return new ChannelRegistry([$fake], [$fake], [$fake], $settings);
    }
}
