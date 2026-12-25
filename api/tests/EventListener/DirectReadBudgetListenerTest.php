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

use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\EventListener\DirectReadBudgetListener;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Event\ToolCallRequested;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class DirectReadBudgetListenerTest extends TestCase
{
    public function testAHeavyReadPastTheBudgetIsRefused(): void
    {
        $listener = $this->listener(directReads: 2);

        self::assertFalse($this->call($listener, 'web_fetch')->isDenied());
        self::assertFalse($this->call($listener, 'rss_check')->isDenied());

        $third = $this->call($listener, 'web_fetch');
        self::assertTrue($third->isDenied());
        self::assertStringContainsString('delegate_task', (string) $third->getDenialReason());
    }

    public function testOnlyHeavyReadsCount(): void
    {
        $listener = $this->listener(directReads: 1);

        self::assertFalse($this->call($listener, 'calendar_list_events', bulkRead: false)->isDenied());
        self::assertFalse($this->call($listener, 'calendar_list_events', bulkRead: false)->isDenied());
        self::assertFalse($this->call($listener, 'web_fetch')->isDenied());
    }

    public function testTheBudgetIsTheTurns(): void
    {
        $listener = $this->listener(directReads: 1);
        $this->call($listener, 'web_fetch');
        self::assertTrue($this->call($listener, 'web_fetch')->isDenied());

        $listener->reset();

        self::assertFalse($this->call($listener, 'web_fetch')->isDenied());
    }

    public function testATurnThatCannotDelegateReadsAsMuchAsItNeeds(): void
    {
        foreach ([[false, true], [true, false]] as [$available, $limitsReads]) {
            $listener = $this->listener(directReads: 0, available: $available, limitsReads: $limitsReads);

            self::assertFalse($this->call($listener, 'web_fetch')->isDenied());
        }
    }

    public function testASubTaskReadsOnItsOwnBudget(): void
    {
        $scope = new SubagentScope();
        $scope->enter();

        self::assertFalse($this->call($this->listener(directReads: 0, scope: $scope), 'web_fetch')->isDenied());
    }

    private function listener(int $directReads, bool $available = true, bool $limitsReads = true, ?SubagentScope $scope = null): DirectReadBudgetListener
    {
        $policy = $this->createStub(DelegationPolicy::class);
        $policy->method('isAvailable')->willReturn($available);
        $policy->method('limitsDirectReads')->willReturn($limitsReads);

        return new DirectReadBudgetListener($policy, $scope ?? new SubagentScope(), new NullLogger(), $directReads);
    }

    private function call(DirectReadBudgetListener $listener, string $name, bool $bulkRead = true): ToolCallRequested
    {
        $metadata = new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, bulkRead: $bulkRead);
        $event = new ToolCallRequested(
            new ToolCall('id', $name, []),
            new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, [ToolMetadata::KEY => $metadata]),
        );

        $listener($event);

        return $event;
    }
}
