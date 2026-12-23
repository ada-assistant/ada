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

namespace App\Tests\Ai\Platform;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Platform\RoutingPlatform;
use App\Ai\Tier\ConfiguredTiers;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;

final class RoutingPlatformTest extends TestCase
{
    public function testARequestGoesToTheProviderOfItsTierWithoutTheRoutingOption(): void
    {
        $seen = [];
        $platform = $this->routing($seen);

        $platform->invoke('big-1', 'Hello', ['temperature' => 0.3, RoutingPlatform::TIER_OPTION => 'deep']);
        $platform->invoke('small-1', 'Hello', [RoutingPlatform::TIER_OPTION => 'fast']);

        self::assertSame([
            // a provider is never sent a field it does not know
            ['big', 'big-1', ['temperature' => 0.3]],
            ['small', 'small-1', []],
        ], $seen);
    }

    public function testARequestNamingNoKnownTierIsRefusedRatherThanSentAnywhere(): void
    {
        $seen = [];
        $platform = $this->routing($seen);

        foreach ([[], [RoutingPlatform::TIER_OPTION => 'gone'], [RoutingPlatform::TIER_OPTION => 7]] as $options) {
            try {
                $platform->invoke('m', 'Hello', $options);
                self::fail('Expected a refusal.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('no configured tier', $e->getMessage());
            }
        }

        self::assertSame([], $seen);
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $seen
     */
    private function routing(array &$seen): RoutingPlatform
    {
        $row = ['options' => [], 'reasoning' => null, 'privacy' => 'public', 'label' => 'x', 'description' => '', 'quota_multiplier' => 1.0, 'inline_memory' => true, 'vision' => false];
        $tiers = new ConfiguredTiers([
            'fast' => ['platform' => 'small', 'model' => 'small-1', 'is_default' => true] + $row,
            'deep' => ['platform' => 'big', 'model' => 'big-1', 'is_default' => false] + $row,
        ]);

        $platforms = $this->createStub(ConfiguredPlatforms::class);
        $platforms->method('get')->willReturnCallback(function (string $name) use (&$seen): PlatformInterface {
            $provider = $this->createStub(PlatformInterface::class);
            $provider->method('invoke')->willReturnCallback(function (string $model, mixed $input, array $options) use (&$seen, $name): DeferredResult {
                $seen[] = [$name, $model, $options];

                return new DeferredResult($this->createStub(ResultConverterInterface::class), $this->createStub(RawResultInterface::class));
            });

            return $provider;
        });

        return new RoutingPlatform($platforms, $tiers);
    }
}
