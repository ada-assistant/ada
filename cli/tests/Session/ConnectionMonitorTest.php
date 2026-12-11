<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Session;

use Ada\Cli\Session\ConnectionMonitor;
use PHPUnit\Framework\TestCase;

final class ConnectionMonitorTest extends TestCase
{
    public function testTheBackoffDoublesFromOneSecondAndStopsAtThirty(): void
    {
        $monitor = new ConnectionMonitor();
        $now = 100.0;
        $monitor->noteDrop($now);

        $delays = [$monitor->nextDelay()];
        for ($i = 0; $i < 6; ++$i) {
            $monitor->noteReconnectAttempt($now);
            $delays[] = $monitor->nextDelay();
        }

        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0, 30.0, 30.0], $delays);
        self::assertSame(6, $monitor->attempts());
    }

    public function testADropIsReportedOnlyTheFirstTimeOfASequence(): void
    {
        $monitor = new ConnectionMonitor();

        self::assertTrue($monitor->noteDrop(10.0));
        self::assertFalse($monitor->noteDrop(11.0));
        self::assertTrue($monitor->isDropped());
    }

    public function testNoAttemptBeforeTheDelayHasPassed(): void
    {
        $monitor = new ConnectionMonitor();
        self::assertFalse($monitor->shouldAttemptReconnect(10.0), 'nothing dropped yet');

        $monitor->noteDrop(10.0);
        self::assertFalse($monitor->shouldAttemptReconnect(10.5));
        self::assertTrue($monitor->shouldAttemptReconnect(11.0));

        $monitor->noteReconnectAttempt(11.0);
        self::assertFalse($monitor->shouldAttemptReconnect(12.9));
        self::assertTrue($monitor->shouldAttemptReconnect(13.0));
    }

    public function testReconnectingResetsTheBackoffAndAllowsANewDrop(): void
    {
        $monitor = new ConnectionMonitor();
        $monitor->noteDrop(10.0);
        $monitor->noteReconnectAttempt(11.0);
        $monitor->noteReconnectAttempt(13.0);

        $monitor->noteReconnected(20.0);

        self::assertFalse($monitor->isDropped());
        self::assertSame(0, $monitor->attempts());
        self::assertSame(1.0, $monitor->nextDelay());
        self::assertTrue($monitor->noteDrop(30.0));
    }

    public function testATurnStallsOnlyAfterTheQuietPeriodAndSaysSoOnce(): void
    {
        $monitor = new ConnectionMonitor(stallSeconds: 90.0);
        $monitor->turnStarted(0.0);

        self::assertFalse($monitor->shouldWarnStall(89.9));
        self::assertTrue($monitor->shouldWarnStall(90.0));
        self::assertFalse($monitor->shouldWarnStall(500.0), 'once per turn');

        $monitor->turnStarted(600.0);
        self::assertTrue($monitor->shouldWarnStall(700.0), 'a new turn can stall again');
    }

    public function testAnEventResetsTheStallTimer(): void
    {
        $monitor = new ConnectionMonitor(stallSeconds: 90.0);
        $monitor->turnStarted(0.0);

        $monitor->noteEvent(80.0);

        self::assertFalse($monitor->shouldWarnStall(150.0));
        self::assertTrue($monitor->shouldWarnStall(170.0));
    }

    public function testNoStallOutsideATurn(): void
    {
        $monitor = new ConnectionMonitor(stallSeconds: 90.0);
        self::assertFalse($monitor->shouldWarnStall(10_000.0));

        $monitor->turnStarted(0.0);
        $monitor->turnEnded();
        self::assertFalse($monitor->shouldWarnStall(10_000.0));
    }
}
