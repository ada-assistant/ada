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

use App\Ai\Streaming\TurnStepCollector;
use App\Enum\MediaKind;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class TurnStepCollectorTest extends TestCase
{
    public function testItIsInactiveUntilATurnBegins(): void
    {
        $collector = new TurnStepCollector(new MockClock());

        self::assertFalse($collector->isActive());

        $collector->begin(1, 2, '2-0');

        self::assertTrue($collector->isActive());
        self::assertSame([1, 2, '2-0'], [$collector->userId(), $collector->conversationId(), $collector->streamId()]);
    }

    public function testATurnThatGoesOnAfterAnApprovalKeepsWhatItAlreadyShowed(): void
    {
        $earlier = ['tool' => 'fs_read', 'detail' => 'calc.php', 'started_at' => '2026-10-05T09:59:00+00:00', 'ended_at' => '2026-10-05T09:59:01+00:00', 'ok' => true];
        $collector = new TurnStepCollector(new MockClock('2026-10-05T10:00:00+00:00'));
        $collector->begin(1, 2, '2-2', [$earlier]);
        $collector->open('fs_edit', 'calc.php');
        $collector->close(true);

        self::assertSame(['fs_read', 'fs_edit'], array_column($collector->steps(), 'tool'));
        self::assertSame($earlier, $collector->steps()[0]);

        $collector->begin(1, 2, '2-2', [$earlier]);

        self::assertSame([$earlier], $collector->steps(), 'a replayed attempt starts from the same steps');
    }

    public function testAStretchOfThinkingIsAStepWithItsTimesOnly(): void
    {
        $clock = new MockClock('2026-10-05T10:00:00+00:00');
        $collector = new TurnStepCollector($clock);
        $collector->begin(1, 2, '2-0');

        self::assertTrue($collector->openReasoning());
        self::assertFalse($collector->openReasoning());
        $clock->modify('+3 seconds');
        self::assertTrue($collector->closeReasoning());
        self::assertFalse($collector->closeReasoning());

        self::assertSame([[
            'tool' => 'reasoning',
            'detail' => null,
            'started_at' => '2026-10-05T10:00:00+00:00',
            'ended_at' => '2026-10-05T10:00:03+00:00',
            'ok' => true,
        ]], $collector->steps());
    }

    public function testAToolCallEndsTheThinkingRatherThanGoingUnderIt(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');

        $collector->openReasoning();
        $collector->open('web_search', null, true);

        self::assertSame(['reasoning', 'web_search'], array_column($collector->steps(), 'tool'));
        self::assertNotNull($collector->steps()[0]['ended_at']);
        self::assertSame(['web_search'], array_column(TurnStepCollector::toolCalls($collector->steps()), 'tool'));
    }

    public function testARunningCallIsNeitherClosedNorInterruptedByThinking(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');
        $collector->open('delegate_task', null);

        self::assertFalse($collector->openReasoning());
        self::assertFalse($collector->closeReasoning());
        self::assertNull($collector->steps()[0]['ended_at']);
    }

    public function testACallIsOpenedThenClosed(): void
    {
        $clock = new MockClock('2026-10-05T10:00:00+00:00');
        $collector = new TurnStepCollector($clock);
        $collector->begin(1, 2, '2-0');

        $collector->open('web_search', '“weather”');
        $clock->modify('+2 seconds');
        $collector->close(true);

        self::assertSame([[
            'tool' => 'web_search',
            'detail' => '“weather”',
            'started_at' => '2026-10-05T10:00:00+00:00',
            'ended_at' => '2026-10-05T10:00:02+00:00',
            'ok' => true,
        ]], $collector->steps());
    }

    public function testCloseOnlyTouchesTheOpenStep(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');

        $collector->close(true);
        $collector->open('a', null);
        $collector->close(false);
        $collector->close(true);

        self::assertCount(1, $collector->steps());
        self::assertFalse($collector->steps()[0]['ok']);
    }

    public function testASubTasksCallsGoUnderTheDelegationWhichThenClosesItself(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');

        $collector->open('delegate_task', 'read the feeds');
        $collector->open('web_fetch', 'a', true);
        $collector->attachSource('feed', 7);
        $collector->close(false, true);
        // a failure reported twice must not close the delegation around the call
        $collector->close(false, true);
        $collector->open('web_fetch', 'b', true);
        $collector->close(true, true);
        $collector->close(true);
        $collector->open('web_search', 'after');

        $steps = $collector->steps();
        self::assertSame(['delegate_task', 'web_search'], array_column($steps, 'tool'));
        self::assertTrue($steps[0]['ok']);
        self::assertNotNull($steps[0]['ended_at']);
        self::assertSame(['a', 'b'], array_column($steps[0]['children'] ?? [], 'detail'));
        self::assertSame([false, true], array_column($steps[0]['children'] ?? [], 'ok'));
        self::assertSame([['type' => 'feed', 'id' => 7]], $steps[0]['children'][0]['sources'] ?? null);
        self::assertArrayNotHasKey('sources', $steps[0]);
        self::assertArrayNotHasKey('children', $steps[1]);
    }

    public function testTheArgumentsAreKeptOnTheStepAndOnASubTasksCall(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');
        $arguments = [['name' => 'content', 'value' => 'x']];

        $collector->open('delegate_task', null, false, $arguments);
        $collector->open('web_fetch', null, true, $arguments);
        $collector->close(true, true);
        $collector->close(true);
        $collector->open('web_search', null);

        $steps = $collector->steps();
        self::assertSame($arguments, $steps[0]['arguments'] ?? null);
        self::assertSame($arguments, $steps[0]['children'][0]['arguments'] ?? null);
        self::assertArrayNotHasKey('arguments', $steps[1]);
    }

    public function testADelegationClosesEvenWhenItsSubTaskLeftACallOpen(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');

        $collector->open('delegate_task', null);
        $collector->open('web_fetch', 'a', true);
        $collector->close(false);

        self::assertFalse($collector->steps()[0]['ok']);
        self::assertSame([null], array_column($collector->steps()[0]['children'] ?? [], 'ended_at'));
    }

    public function testTheSitesOfTheLinksACallBroughtBackAreKeptOnceAndCapped(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');

        $collector->attachLink('https://nowhere.test/a');
        $collector->open('web_search', null);
        $collector->attachLink('https://www.example.org/a');
        $collector->attachLink('https://example.org/b');
        $collector->attachLink('not a url');
        for ($i = 0; $i < 10; ++$i) {
            $collector->attachLink('https://site'.$i.'.test/');
        }
        $collector->close(true);
        $collector->attachLink('https://late.test/');

        $hosts = $collector->steps()[0]['hosts'] ?? [];
        self::assertCount(8, $hosts);
        self::assertSame(['example.org', 'site0.test'], \array_slice($hosts, 0, 2));
    }

    public function testASourceIsAttachedOnceToTheOpenStep(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, 's');
        $collector->open('calendar_list_events', null);

        $collector->attachSource('calendar', 4);
        $collector->attachSource('calendar', 4);
        $collector->attachSource('feed', 4);

        self::assertSame([['type' => 'calendar', 'id' => 4], ['type' => 'feed', 'id' => 4]], $collector->steps()[0]['sources']);
    }

    public function testASourceIsIgnoredWithoutAnOpenStep(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->attachSource('calendar', 4);
        $collector->begin(1, 2, 's');
        $collector->open('calendar_list_events', null);
        $collector->close(true);
        $collector->attachSource('calendar', 4);

        self::assertArrayNotHasKey('sources', $collector->steps()[0]);
    }

    public function testMediaAreAttachedToTheOpenStepOnly(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->attachMedia('before-any-step', MediaKind::Image);
        $collector->begin(1, 2, 's');
        $collector->open('image_generate', null);

        $collector->attachMedia('a', MediaKind::Image);
        $collector->attachMedia('b', MediaKind::Audio);
        $collector->close(true);
        $collector->attachMedia('after-close', MediaKind::Video);

        self::assertSame([['id' => 'a', 'kind' => 'image'], ['id' => 'b', 'kind' => 'audio']], $collector->steps()[0]['media']);
    }

    public function testBeginStartsAFreshList(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');
        $collector->open('a', null);

        $collector->begin(1, 2, '2-0');

        self::assertSame([], $collector->steps());
    }

    public function testResetDeactivatesTheCollector(): void
    {
        $collector = new TurnStepCollector(new MockClock());
        $collector->begin(1, 2, '2-0');
        $collector->open('a', null);

        $collector->reset();

        self::assertFalse($collector->isActive());
        self::assertSame([], $collector->steps());
    }
}
