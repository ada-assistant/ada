<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Api\Dto\ReasoningMode;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Tui\Prompt\TierPrompt;
use PHPUnit\Framework\TestCase;

final class TierPromptTest extends TestCase
{
    /** @var list<array{0: Tier, 1: ReasoningMode|null}> */
    private array $picked = [];

    public function testATierWithoutModesFinishesAtOnce(): void
    {
        $prompt = $this->prompt();

        $step = $prompt->onSelect('fast', 'Fast (private)');

        self::assertTrue($step->finished);
        self::assertCount(1, $this->picked);
        self::assertSame('fast', $this->picked[0][0]->name);
        self::assertNull($this->picked[0][1]);
    }

    public function testATierWithModesAsksForTheModeBeforePicking(): void
    {
        $prompt = $this->prompt();

        $step = $prompt->onSelect('expert', 'Expert (public)');

        self::assertFalse($step->finished);
        self::assertCount(0, $this->picked);
        self::assertStringContainsString('Expert', $prompt->header());
        self::assertSame(['off', 'deep'], array_column($prompt->items(), 'value'));
        self::assertSame('Off (default)', $prompt->items()[0]['label']);

        self::assertTrue($prompt->onSelect('deep', 'Deep')->finished);
        self::assertCount(1, $this->picked);
        self::assertSame('deep', $this->picked[0][1]?->name);
    }

    public function testTheDefaultSuffixFollowsTheFlaggedMode(): void
    {
        $prompt = new TierPrompt([
            new Tier('expert', 'Expert', 'Deep', true, 'public', [
                new ReasoningMode('off', 'Off', ''),
                new ReasoningMode('balanced', 'Balanced', '', true),
                new ReasoningMode('deep', 'Deep', ''),
            ]),
        ], static function (): void {
        });
        $prompt->onSelect('expert', 'Expert');

        self::assertSame(['Off', 'Balanced (default)', 'Deep'], array_column($prompt->items(), 'label'));
    }

    public function testAnUnknownTierPicksNothing(): void
    {
        self::assertTrue($this->prompt()->onSelect('ghost', 'Ghost')->finished);
        self::assertCount(0, $this->picked);
    }

    private function prompt(): TierPrompt
    {
        return new TierPrompt([
            new Tier('fast', 'Fast', 'Quick', true, 'private', []),
            new Tier('expert', 'Expert', 'Deep', false, 'public', [
                new ReasoningMode('off', 'Off', 'No thinking'),
                new ReasoningMode('deep', 'Deep', 'Think hard'),
            ]),
        ], function (Tier $tier, ?ReasoningMode $mode): void {
            $this->picked[] = [$tier, $mode];
        });
    }
}
