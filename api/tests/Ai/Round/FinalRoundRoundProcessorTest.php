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

use App\Ai\ConversationContext;
use App\Ai\History\ToolRounds;
use App\Ai\Round\FinalRoundRoundProcessor;
use App\Ai\Round\Round;
use App\Ai\Subagent\SubagentScope;
use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class FinalRoundRoundProcessorTest extends TestCase
{
    public function testToolsStayWhileTheBudgetIsNotSpent(): void
    {
        $round = $this->round(2);

        $this->processor(3)->process($round);

        self::assertArrayHasKey('tools', $round->getOptions());
    }

    /**
     * The block of tools is the head of the prompt a provider caches on: taken away on the round
     * that re-sends everything the turn has read, it would make that round the dearest of all.
     */
    public function testOnceTheBudgetIsSpentTheToolsStayButCallingOneIsForbidden(): void
    {
        $round = $this->round(3);
        $tools = $round->getOptions()['tools'];
        $before = \count($round->getMessageBag()->getMessages());

        $this->processor(3)->process($round);

        self::assertSame($tools, $round->getOptions()['tools']);
        self::assertSame('none', $round->getOptions()['tool_choice']);
        self::assertCount($before + 1, $round->getMessageBag()->getMessages());
    }

    public function testAModelThatCalledAToolAnywayFindsNoneOnTheSpareRound(): void
    {
        $round = $this->round(4);

        $this->processor(3)->process($round);

        self::assertArrayNotHasKey('tools', $round->getOptions());
        self::assertArrayNotHasKey('tool_choice', $round->getOptions());
    }

    // an earlier turn's rounds come back with its answer: they spent that turn's budget, not this one's
    public function testTheRoundsOfAnEarlierTurnDoNotCount(): void
    {
        $replayed = ToolRounds::toMessages(array_map(
            static fn (int $i): array => ['calls' => [['id' => 'old'.$i, 'name' => 'rss_list_entries', 'arguments' => []]], 'results' => [['id' => 'old'.$i, 'content' => '{}']]],
            range(1, 5),
        ));
        $live = $this->round(2);
        $bag = new MessageBag(Message::ofUser('earlier'), ...$replayed, ...[Message::ofAssistant('earlier answer')], ...$live->getMessageBag()->getMessages());
        $round = new Round('gpt', $bag, $live->getOptions());

        $this->processor(3)->process($round);

        self::assertArrayNotHasKey('tool_choice', $round->getOptions());
    }

    // reading, editing and checking a change takes far more rounds than a chat answer
    public function testATerminalTurnHasItsOwnLargerBudget(): void
    {
        $context = new ConversationContext();
        $context->set((new Conversation())->setSurface(ConversationSurface::CLI));
        $terminal = new FinalRoundRoundProcessor(new SubagentScope(), new NullLogger(), 3, 6, $context);

        $round = $this->round(5);
        $terminal->process($round);
        self::assertArrayNotHasKey('tool_choice', $round->getOptions());

        $round = $this->round(6);
        $terminal->process($round);
        self::assertSame('none', $round->getOptions()['tool_choice']);

        // a chat on the same installation keeps the smaller one
        $context->set(new Conversation());
        $round = $this->round(3);
        $terminal->process($round);
        self::assertSame('none', $round->getOptions()['tool_choice']);
    }

    public function testTheRequestForAnAnswerAsksWhereTheWorkStopped(): void
    {
        self::assertStringContainsString('where you stopped and what is left', FinalRoundRoundProcessor::FINAL_ANSWER_REQUEST);
    }

    public function testASubTaskKeepsItsOwnBudget(): void
    {
        $scope = new SubagentScope();
        $scope->enter();
        $round = $this->round(5);

        $this->processor(3, $scope)->process($round);

        self::assertArrayHasKey('tools', $round->getOptions());
    }

    private function processor(int $max, ?SubagentScope $scope = null): FinalRoundRoundProcessor
    {
        return new FinalRoundRoundProcessor($scope ?? new SubagentScope(), new NullLogger(), $max);
    }

    private function round(int $toolRounds): Round
    {
        $bag = new MessageBag(Message::ofUser('weekly watch'));
        for ($i = 0; $i < $toolRounds; ++$i) {
            $call = new ToolCall('id'.$i, 'rss_list_entries', []);
            $bag->add(Message::ofAssistant(new ToolCallResult([$call])));
            $bag->add(Message::ofToolCall($call, '{}'));
        }

        return new Round('gpt', $bag, ['tools' => [new Tool(new ExecutionReference(self::class, '__invoke'), 'rss_list_entries', 'd')]]);
    }
}
