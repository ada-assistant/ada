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

namespace App\Tests\EventListener;

use App\Ai\Subagent\SubagentScope;
use App\Ai\Subagent\SubagentUsageCollector;
use App\EventListener\SubagentUsageListener;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class SubagentUsageListenerTest extends TestCase
{
    public function testEveryInvocationOfADelegatedSubTaskAccumulates(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $collector = new SubagentUsageCollector();
        $listener = new SubagentUsageListener($scope, $collector);

        // three rounds of a tool loop: the last result is the only one the agent returns
        $listener($this->event(500, 20));
        $listener($this->event(700, 30));
        $listener($this->event(900, 40));

        self::assertSame([2100, 90, 0], $collector->drain());
    }

    public function testTheParentTurnIsNeverMeteredHere(): void
    {
        $collector = new SubagentUsageCollector();

        // scope closed: the parent turn's usage comes from the stream, via ConversationRunner
        (new SubagentUsageListener(new SubagentScope(), $collector))($this->event(500, 20));

        self::assertSame([0, 0, 0], $collector->drain());
    }

    public function testAResultWithoutUsageMetadataIsIgnored(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        $collector = new SubagentUsageCollector();

        (new SubagentUsageListener($scope, $collector))(
            new ResultConvertedEvent(new Model('test-model'), new TextResult('Report.')),
        );

        self::assertSame([0, 0, 0], $collector->drain());
    }

    public function testDrainStartsOver(): void
    {
        $collector = new SubagentUsageCollector();
        $collector->add(10, 5);

        self::assertSame([10, 5, 0], $collector->drain());
        self::assertSame([0, 0, 0], $collector->drain());
    }

    private function event(int $promptTokens, int $completionTokens): ResultConvertedEvent
    {
        $result = new TextResult('Report.');
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: $promptTokens, completionTokens: $completionTokens));

        return new ResultConvertedEvent(new Model('test-model'), $result);
    }
}
