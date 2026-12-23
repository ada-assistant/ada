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

use App\Ai\Tier\ReasoningModes;
use App\Ai\Tier\Tier;
use PHPUnit\Framework\TestCase;

final class TierTest extends TestCase
{
    public function testTheModelOutranksTheCallersDefaultsAndTheModeOutranksTheModel(): void
    {
        $tier = $this->tier(['max_tokens' => 512, 'reasoning_effort' => 'high', 'temperature' => 0.2]);

        self::assertSame(
            ['stream' => true, 'max_tokens' => 512, 'reasoning_effort' => 'low', 'temperature' => 0.2],
            $tier->callOptions(['stream' => true, 'max_tokens' => 4096], 'light'),
        );
    }

    public function testAnUnknownOrMissingModeIsTheDefaultOne(): void
    {
        $tier = $this->tier();

        self::assertSame(['reasoning_effort' => 'high'], $tier->callOptions());
        self::assertSame(['reasoning_effort' => 'high'], $tier->callOptions(mode: 'gone'));
    }

    public function testAnInternalTaskRunsOnTheInternalModeWhateverWasPicked(): void
    {
        self::assertSame(['max_tokens' => 64, 'reasoning_effort' => 'none'], $this->tier(['reasoning_effort' => 'high'])->internalCallOptions(['max_tokens' => 64]));
    }

    public function testAModelWithoutReasoningModesOnlySendsItsOptions(): void
    {
        $tier = new Tier('fast', 'Fast', '', 'p', 'm', ['temperature' => 0.1], 1.0, true);

        self::assertSame(['temperature' => 0.1], $tier->callOptions(mode: 'deep'));
        self::assertSame(['temperature' => 0.1], $tier->internalCallOptions());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function tier(array $options = []): Tier
    {
        return new Tier('fast', 'Fast', '', 'p', 'm', $options, 1.0, true, new ReasoningModes([
            'deep' => ['label' => 'Deep', 'description' => '', 'options' => ['reasoning_effort' => 'high'], 'is_internal' => false, 'is_default' => true],
            'light' => ['label' => 'Light', 'description' => '', 'options' => ['reasoning_effort' => 'low'], 'is_internal' => false, 'is_default' => false],
            'off' => ['label' => 'Off', 'description' => '', 'options' => ['reasoning_effort' => 'none'], 'is_internal' => true, 'is_default' => false],
        ]));
    }
}
