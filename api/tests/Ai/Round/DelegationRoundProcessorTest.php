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

namespace App\Tests\Ai\Round;

use App\Ai\Round\DelegationRoundProcessor;
use App\Ai\Round\FinalRoundRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Subagent\DelegationPolicy;
use App\Ai\Subagent\SubagentScope;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class DelegationRoundProcessorTest extends TestCase
{
    public function testReadsStayUnderTheBudget(): void
    {
        $round = $this->round(['rss_list_entries', 'web_fetch']);

        $this->processor()->process($round);

        self::assertContains('rss_list_entries', $this->names($round));
    }

    public function testBulkReadsAreWithheldOnceTheBudgetIsSpent(): void
    {
        $round = $this->round(['rss_list_entries', 'web_fetch', 'web_search']);

        $this->processor()->process($round);

        self::assertSame(['calendar_list_events', 'delegate_task'], $this->names($round));
    }

    public function testAZeroBudgetWithholdsTheReadsFromTheFirstRound(): void
    {
        $round = $this->round([]);

        $this->processor(directReads: 0)->process($round);

        self::assertSame(['calendar_list_events', 'delegate_task'], $this->names($round));
    }

    public function testOnlyBulkReadsCount(): void
    {
        $round = $this->round(['calendar_list_events', 'calendar_list_events', 'calendar_list_events']);

        $this->processor()->process($round);

        self::assertContains('rss_list_entries', $this->names($round));
    }

    public function testDelegationIsWithheldWhereItSavesNothing(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch']);

        $this->processor(available: false)->process($round);

        self::assertSame(['calendar_list_events', 'rss_list_entries', 'web_fetch', 'web_search'], $this->names($round));
    }

    public function testNothingIsWithheldWithoutTheDelegationTool(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch'], withDelegate: false);

        $this->processor()->process($round);

        self::assertContains('web_fetch', $this->names($round));
    }

    public function testASpentDelegationLimitWithholdsDelegateTask(): void
    {
        $round = $this->round(['web_fetch']);

        $this->processor(scope: $this->spentScope())->process($round);

        self::assertNotContains('delegate_task', $this->names($round));
        self::assertContains('web_fetch', $this->names($round));
    }

    public function testACliTurnKeepsItsReadsWhateverItHasAlreadyRead(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch', 'web_fetch']);

        $this->processor(limitsReads: false)->process($round);

        self::assertContains('web_fetch', $this->names($round));
        self::assertContains('delegate_task', $this->names($round));
    }

    public function testACliTurnLosesDelegateTaskOnceDelegatingIsSpentButKeepsItsReads(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch', 'web_fetch']);

        $this->processor(limitsReads: false, scope: $this->spentScope())->process($round);

        self::assertNotContains('delegate_task', $this->names($round));
        self::assertContains('web_fetch', $this->names($round));
    }

    public function testNothingIsLeftToCallOnceReadingAndDelegatingAreSpent(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch']);
        $before = \count($round->getMessageBag()->getMessages());

        $this->processor(scope: $this->spentScope())->process($round);

        self::assertArrayNotHasKey('tools', $round->getOptions());
        self::assertCount($before + 1, $round->getMessageBag()->getMessages());
        self::assertSame(FinalRoundRoundProcessor::FINAL_ANSWER_REQUEST, $this->lastText($round));
    }

    public function testTheFinalAnswerIsRequestedOnlyOnce(): void
    {
        $round = $this->round(['web_fetch', 'web_fetch', 'web_fetch']);
        $processor = $this->processor(scope: $this->spentScope());

        $processor->process($round);
        $processor->process($round);

        self::assertCount(5, $round->getMessageBag()->getMessages());
    }

    public function testTheBudgetIsLoggedOncePerTurn(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('info');

        $processor = $this->processor(logger: $logger);

        $processor->process($this->round(['web_fetch', 'web_fetch', 'web_fetch']));
        $processor->process($this->round(['web_fetch', 'web_fetch', 'web_fetch']));
        $processor->reset();
        $processor->process($this->round(['web_fetch', 'web_fetch', 'web_fetch']));
    }

    private function spentScope(): SubagentScope
    {
        $scope = new SubagentScope(maxDelegations: 1);
        $scope->registerDelegation();

        return $scope;
    }

    private function lastText(Round $round): ?string
    {
        $last = $round->getMessageBag()->latestAs(Role::User);
        \assert($last instanceof UserMessage);

        return $last->asText();
    }

    private function processor(int $directReads = 3, bool $available = true, ?LoggerInterface $logger = null, ?SubagentScope $scope = null, bool $limitsReads = true): DelegationRoundProcessor
    {
        $policy = $this->createStub(DelegationPolicy::class);
        $policy->method('isAvailable')->willReturn($available);
        $policy->method('limitsDirectReads')->willReturn($limitsReads);

        return new DelegationRoundProcessor($policy, $scope ?? new SubagentScope(), $logger ?? new NullLogger(), $directReads);
    }

    /**
     * @param list<string> $calls tools already called this turn
     */
    private function round(array $calls, bool $withDelegate = true): Round
    {
        $bag = new MessageBag(Message::ofUser('weekly watch'));
        foreach ($calls as $i => $name) {
            $bag->add(Message::ofToolCall(new ToolCall('id'.$i, $name, []), '{}'));
        }

        $tools = [$this->tool('calendar_list_events', false), $this->tool('rss_list_entries', true), $this->tool('web_fetch', true), $this->tool('web_search', true)];
        if ($withDelegate) {
            $tools[] = $this->tool('delegate_task', false);
        }

        return new Round('gpt', $bag, ['tools' => $tools]);
    }

    private function tool(string $name, bool $bulkRead): Tool
    {
        $metadata = new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, bulkRead: $bulkRead);

        return new Tool(new ExecutionReference(\stdClass::class), $name, 'description', null, [ToolMetadata::KEY => $metadata]);
    }

    /**
     * @return list<string>
     */
    private function names(Round $round): array
    {
        return array_map(static fn (Tool $tool): string => $tool->getName(), $round->getOptions()['tools']);
    }
}
