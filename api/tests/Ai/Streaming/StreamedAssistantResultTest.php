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

namespace App\Tests\Ai\Streaming;

use App\Ai\Streaming\StreamedAssistantResult;
use PHPUnit\Framework\TestCase;

final class StreamedAssistantResultTest extends TestCase
{
    /**
     * @return array{tool: string, detail: null, started_at: string, ended_at: string, ok: true}
     */
    private static function step(string $tool): array
    {
        return ['tool' => $tool, 'detail' => null, 'started_at' => '2026-12-20T08:00:00+00:00', 'ended_at' => '2026-12-20T08:00:01+00:00', 'ok' => true];
    }

    public function testItKnowsWhichToolTheTurnEndedWith(): void
    {
        $result = new StreamedAssistantResult('Done.', steps: [self::step('weather'), self::step('task_stay_silent')]);

        self::assertTrue($result->endedWithTool('task_stay_silent'));
        self::assertFalse($result->endedWithTool('weather'));
    }

    public function testThinkingAfterTheLastToolDoesNotCount(): void
    {
        $result = new StreamedAssistantResult('x', steps: [self::step('task_stay_silent'), self::step('reasoning')]);

        self::assertTrue($result->endedWithTool('task_stay_silent'));
    }

    public function testAToolFollowedByMoreWorkIsNotTheEnd(): void
    {
        self::assertFalse((new StreamedAssistantResult('x', steps: [self::step('task_stay_silent'), self::step('weather')]))->endedWithTool('task_stay_silent'));
    }

    public function testATurnWithoutStepsEndedWithNothing(): void
    {
        self::assertFalse((new StreamedAssistantResult('x'))->endedWithTool('task_stay_silent'));
    }
}
