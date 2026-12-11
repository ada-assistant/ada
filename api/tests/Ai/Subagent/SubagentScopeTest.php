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

namespace App\Tests\Ai\Subagent;

use App\Ai\Subagent\SubagentScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SubagentScopeTest extends TestCase
{
    public function testASubTaskGetsAShareOfTheTurnBudget(): void
    {
        $clock = new MockClock('2026-01-01 10:00:00');
        $scope = new SubagentScope($clock, 300.0, 3);

        $scope->registerDelegation();
        $scope->enter();
        $clock->sleep(99);
        self::assertFalse($scope->isTimeExhausted());
        $clock->sleep(2);
        self::assertTrue($scope->isTimeExhausted());
    }

    public function testDelegationIsExhaustedByTheCountOrByTheClock(): void
    {
        $clock = new MockClock('2026-01-01 10:00:00');
        $scope = new SubagentScope($clock, 300.0, 2);
        self::assertFalse($scope->isDelegationExhausted());

        $scope->registerDelegation();
        self::assertFalse($scope->isDelegationExhausted());
        $scope->registerDelegation();
        self::assertTrue($scope->isDelegationExhausted());

        $scope->reset();
        $scope->registerDelegation();
        $clock->sleep(301);
        self::assertTrue($scope->isDelegationExhausted());
    }

    public function testReportsLastForTheTurnOnly(): void
    {
        $scope = new SubagentScope();
        $scope->recordReport('one');
        $scope->enter();
        $scope->leave();
        $scope->recordReport('two');

        self::assertSame(['one', 'two'], $scope->reports());

        $scope->reset();

        self::assertSame([], $scope->reports());
    }

    public function testTheFirstDelegationCannotLeaveTheNextOnesWithNothing(): void
    {
        $clock = new MockClock('2026-01-01 10:00:00');
        $scope = new SubagentScope($clock, 300.0, 3);

        $scope->registerDelegation();
        $scope->enter();
        $clock->sleep(250);
        $scope->leave();
        self::assertFalse($scope->isTimeExhausted());

        $scope->registerDelegation();
        $scope->enter();
        self::assertFalse($scope->isTimeExhausted());
        $clock->sleep(50);
        self::assertTrue($scope->isTimeExhausted());
    }

    public function testASliceNeverOutlastsTheTurn(): void
    {
        $clock = new MockClock('2026-01-01 10:00:00');
        $scope = new SubagentScope($clock, 300.0, 3);

        $scope->registerDelegation();
        $clock->sleep(290);
        $scope->enter();
        $clock->sleep(11);

        self::assertTrue($scope->isTimeExhausted());
    }

    public function testNoDeadlineWhenTheDurationIsZero(): void
    {
        $clock = new MockClock('2026-01-01 10:00:00');
        $scope = new SubagentScope($clock, 0.0, 3);

        $scope->registerDelegation();
        $scope->enter();
        $clock->sleep(100000);

        self::assertFalse($scope->isTimeExhausted());
    }
}
