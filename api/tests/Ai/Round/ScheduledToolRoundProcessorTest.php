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

use App\Ai\Round\Round;
use App\Ai\Round\ScheduledToolRoundProcessor;
use App\Entity\ScheduledTask;
use App\Enum\PolicyDecision;
use App\Enum\TaskNotifyMode;
use App\Enum\ToolDisclosure;
use App\Schedule\ScheduledRunScope;
use App\Tool\Support\ToolMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

final class ScheduledToolRoundProcessorTest extends TestCase
{
    public function testOutsideAScheduledRunNeitherToolIsOffered(): void
    {
        self::assertSame(['web_fetch'], $this->offered(new ScheduledRunScope()));
    }

    public function testASilentTaskGetsSilenceOnly(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT));

        self::assertSame(['task_stay_silent', 'web_fetch'], $this->offered($scope));
    }

    public function testATaskThatRemembersGetsTheNotebookOnly(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setRemember(true));

        self::assertSame(['task_note_save', 'web_fetch'], $this->offered($scope));
    }

    public function testOnceSilenceIsAskedForTheSameToolsStayButCallingOneIsForbidden(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT)->setRemember(true));
        $before = $this->offered($scope);
        $scope->staySilent('quiet');

        $silent = new ToolCall('s', 'task_stay_silent', []);
        $round = $this->round(Message::ofAssistant(new ToolCallResult([$silent])), Message::ofToolCall($silent, '{}'));
        (new ScheduledToolRoundProcessor($scope))->process($round);

        self::assertSame($before, array_map(static fn (Tool $t): string => $t->getName(), $round->getOptions()['tools']));
        self::assertSame('none', $round->getOptions()['tool_choice']);
    }

    public function testAModelThatGoesOnCallingToolsAfterStayingSilentFindsNone(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin((new ScheduledTask())->setNotifyMode(TaskNotifyMode::WHEN_RELEVANT));
        $scope->staySilent('quiet');

        $silent = new ToolCall('s', 'task_stay_silent', []);
        $again = new ToolCall('f', 'web_fetch', []);
        $round = $this->round(
            Message::ofAssistant(new ToolCallResult([$silent])),
            Message::ofToolCall($silent, '{}'),
            Message::ofAssistant(new ToolCallResult([$again])),
            Message::ofToolCall($again, '{}'),
        );
        (new ScheduledToolRoundProcessor($scope))->process($round);

        self::assertArrayNotHasKey('tools', $round->getOptions());
    }

    public function testAPlainScheduledTaskGetsNeither(): void
    {
        $scope = new ScheduledRunScope();
        $scope->begin(new ScheduledTask());

        self::assertSame(['web_fetch'], $this->offered($scope));
    }

    private function round(MessageInterface ...$messages): Round
    {
        $tool = static fn (string $name): Tool => new Tool(new ExecutionReference('Acme\\Tool'), $name, 'Does '.$name, null, [ToolMetadata::KEY => new ToolMetadata('l', 'lucide:i', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY)]);

        return new Round('gpt', new MessageBag(Message::forSystem('Base prompt.'), ...$messages), ['tools' => [$tool('task_stay_silent'), $tool('task_note_save'), $tool('web_fetch')]]);
    }

    /**
     * @return list<string>
     */
    private function offered(ScheduledRunScope $scope): array
    {
        $round = $this->round();

        (new ScheduledToolRoundProcessor($scope))->process($round);

        /** @var list<Tool> $tools */
        $tools = $round->getOptions()['tools'] ?? [];

        return array_map(static fn (Tool $t): string => $t->getName(), $tools);
    }
}
