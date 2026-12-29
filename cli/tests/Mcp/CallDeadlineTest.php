<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Mcp;

use Ada\Cli\Mcp\CallDeadline;
use PHPUnit\Framework\TestCase;

final class CallDeadlineTest extends TestCase
{
    public function testNothingIsCutBeforeACallStarted(): void
    {
        self::assertSame(120.0, (new CallDeadline())->within(120.0));
    }

    public function testWhatAdaAddsFitsInsideTheServersWait(): void
    {
        $deadline = new CallDeadline();

        $deadline->start(60, ['path' => 'a.php']);
        self::assertEqualsWithDelta(55.0, $deadline->within(120.0), 0.5);
        self::assertSame(30.0, $deadline->within(30.0));

        // an older server says nothing: its default patience
        $deadline->start(null, []);
        self::assertEqualsWithDelta(55.0, $deadline->within(120.0), 0.5);

        $deadline->start(20, []);
        self::assertEqualsWithDelta(15.0, $deadline->within(30.0), 0.5);
    }

    public function testACallGivenItsOwnTimeoutIsWaitedForThatLong(): void
    {
        $deadline = new CallDeadline();
        $deadline->start(60, ['command' => 'make test', 'timeout' => 300]);

        self::assertEqualsWithDelta(310.0, $deadline->within(600.0), 0.5);
    }

    public function testThereIsAlwaysAMomentLeft(): void
    {
        $deadline = new CallDeadline();
        $deadline->start(1, []);

        self::assertSame(1.0, $deadline->within(30.0));
    }
}
