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

namespace App\Tests\Schedule;

use App\Enum\ScheduleFrequency;
use App\Schedule\CoreSchedulePresetProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CoreSchedulePresetProvider — the core-owned ?preset=<id> drafts.
 */
final class CoreSchedulePresetProviderTest extends TestCase
{
    public function testYieldsDailyBriefingAndEveningPreview(): void
    {
        $presets = iterator_to_array((new CoreSchedulePresetProvider())->presets());

        self::assertCount(2, $presets);
        self::assertSame(['daily-briefing', 'evening-preview'], array_map(static fn ($p) => $p->id, $presets));
    }

    public function testDailyBriefingIsDaily(): void
    {
        $preset = $this->findPreset('daily-briefing');

        self::assertSame(ScheduleFrequency::DAILY, $preset->frequency);
        self::assertSame('08:00', $preset->time);
        self::assertSame([], $preset->weekdays);
        self::assertNull($preset->requiresSetupKey);
        self::assertSame('scheduled_task.preset.daily_briefing.title', $preset->titleKey);
        self::assertSame('scheduled_task.preset.daily_briefing.description', $preset->descriptionKey);
        self::assertSame('scheduled_task.preset.daily_briefing.prompt', $preset->promptKey);
    }

    public function testEveningPreviewIsDaily(): void
    {
        $preset = $this->findPreset('evening-preview');

        self::assertSame(ScheduleFrequency::DAILY, $preset->frequency);
        self::assertSame('21:00', $preset->time);
        self::assertSame([], $preset->weekdays);
    }

    private function findPreset(string $id): \App\Schedule\SchedulePreset
    {
        foreach ((new CoreSchedulePresetProvider())->presets() as $preset) {
            if ($preset->id === $id) {
                return $preset;
            }
        }

        throw new \RuntimeException(\sprintf('Preset "%s" not found.', $id));
    }
}
