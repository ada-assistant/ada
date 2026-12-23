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

namespace App\Tests\Ai\Tier;

use App\Ai\Platform\ConfiguredPlatforms;
use App\Ai\Tier\MemoryLlmFactory;
use App\Tests\Double\StaticConfigStore;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;

final class MemoryLlmFactoryTest extends TestCase
{
    private const array PLATFORMS = ['tiny' => ['base_url' => 'https://tiny.example'], 'big' => ['base_url' => 'https://big.example']];

    public function testItRunsOnTheNamedMemoryModelWithItsOptions(): void
    {
        $called = $this->call([
            'platforms' => self::PLATFORMS,
            'models' => ['memory' => ['platform' => 'tiny', 'model' => 'tiny-1', 'options' => ['temperature' => 0.2]], 'chat' => ['platform' => 'big', 'model' => 'big-1']],
            'agents' => ['fast' => ['model' => 'chat', 'label' => 'Fast']],
            'advanced' => ['memory' => ['model' => 'memory']],
        ]);

        self::assertSame(['tiny', 'tiny-1', ['temperature' => 0.2]], $called);
    }

    public function testItFallsBackToTheDefaultTiersModel(): void
    {
        $called = $this->call([
            'platforms' => self::PLATFORMS,
            'models' => ['chat' => ['platform' => 'big', 'model' => 'big-1']],
            'agents' => ['fast' => ['model' => 'chat', 'label' => 'Fast']],
        ]);

        self::assertSame(['big', 'big-1', []], $called);
    }

    public function testWithNoTierItIsBuiltAndOnlyFailsWhenCalled(): void
    {
        $llm = (new MemoryLlmFactory(new StaticConfigStore(), $this->createStub(ConfiguredPlatforms::class)))->create();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No model is configured');
        $llm->invoke('Hello');
    }

    public function testTheModeMarkedInternalWinsWhateverTheDefaultIs(): void
    {
        self::assertSame(['think' => false], MemoryLlmFactory::internalReasoningOptions([
            'high' => ['options' => ['think' => true], 'is_default' => true],
            'off' => ['options' => ['think' => false], 'is_internal' => true],
        ]));
    }

    public function testWithoutAnInternalModeTheFlaggedDefaultStandsInThenTheFirstOne(): void
    {
        self::assertSame(['effort' => 'low'], MemoryLlmFactory::internalReasoningOptions([
            'high' => ['options' => ['effort' => 'high']],
            'low' => ['options' => ['effort' => 'low'], 'is_default' => true],
        ]));
        self::assertSame(['effort' => 'high'], MemoryLlmFactory::internalReasoningOptions([
            'high' => ['options' => ['effort' => 'high']],
            'low' => ['options' => ['effort' => 'low']],
        ]));
        self::assertSame([], MemoryLlmFactory::internalReasoningOptions(null));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{string, string, array<string, mixed>} the provider, the model and the options of the call
     */
    private function call(array $document): array
    {
        $called = [];
        $platforms = $this->createStub(ConfiguredPlatforms::class);
        $platforms->method('get')->willReturnCallback(function (string $name) use (&$called): PlatformInterface {
            $platform = $this->createStub(PlatformInterface::class);
            $platform->method('invoke')->willReturnCallback(static function (string $model, MessageBag $input, array $options) use (&$called, $name): never {
                $called = [$name, $model, $options];

                throw new \RuntimeException('stop here');
            });

            return $platform;
        });

        // OneShotLlm swallows the failure of a call and answers '': what was asked is what matters here
        (new MemoryLlmFactory(new StaticConfigStore($document), $platforms))->create()->invoke('Hello');

        return $called;
    }
}
