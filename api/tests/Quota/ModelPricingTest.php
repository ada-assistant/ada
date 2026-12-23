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

namespace App\Tests\Quota;

use App\Enum\UsageSource;
use App\Quota\ModelPricing;
use App\Quota\UsageEntry;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;

final class ModelPricingTest extends TestCase
{
    private const array DOCUMENT = [
        'platforms' => ['p' => ['base_url' => 'https://llm.example', 'api_key' => 'k']],
        'models' => [
            'cached' => ['platform' => 'p', 'model' => 'a', 'price' => ['input' => 3, 'output' => 15, 'cached_input' => 0.3]],
            'plain' => ['platform' => 'p', 'model' => 'b', 'price' => ['input' => 2, 'output' => 4]],
            'free' => ['platform' => 'p', 'model' => 'c'],
            'images' => ['platform' => 'p', 'model' => 'd', 'modalities' => ['output' => ['image']], 'price' => ['unit' => 0.04]],
        ],
    ];

    private function cost(string $model, UsageSource $source = UsageSource::CHAT, int $input = 0, int $output = 0, int $cached = 0): ?int
    {
        return new ModelPricing(new StaticConfigStore(self::DOCUMENT))->cost(new UsageEntry(1, $source, '', $model, $input, $output, $cached));
    }

    public function testCachedTokensArePricedApartFromTheRestOfTheInput(): void
    {
        // 600 x 3 + 400 x 0.3 + 100 x 15, in millionths
        self::assertSame(3420, $this->cost('cached', input: 1000, output: 100, cached: 400));
    }

    public function testWithoutACachedPriceTheInputPriceApplies(): void
    {
        self::assertSame(2400, $this->cost('plain', input: 1000, output: 100, cached: 400));
    }

    public function testMediaIsPricedPerGeneration(): void
    {
        self::assertSame(40_000, $this->cost('images', UsageSource::MEDIA, output: 4000));
    }

    public function testAModelWithoutAPriceHasNoCostRatherThanZero(): void
    {
        self::assertNull($this->cost('free', input: 1000));
        self::assertNull($this->cost('gone', input: 1000));
    }
}
