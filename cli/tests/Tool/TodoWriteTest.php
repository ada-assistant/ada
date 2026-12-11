<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Tool\TodoWrite;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class TodoWriteTest extends TestCase
{
    private TodoList $list;
    private TodoWrite $tool;

    protected function setUp(): void
    {
        $this->list = new TodoList();
        $handle = new ConversationHandle();
        $handle->set('conv-1');
        $this->tool = new TodoWrite($this->list, $handle);
    }

    public function testItReplacesTheWholeListAndIsReadOnly(): void
    {
        self::assertTrue($this->tool->readOnly());

        $this->tool->call(['todos' => [['content' => 'Read the code', 'status' => 'done'], ['content' => 'Fix it', 'status' => 'in_progress']]]);
        $result = json_decode($this->tool->call(['todos' => [['content' => 'Ship', 'status' => 'pending']]]), true);

        self::assertSame(['status' => 'updated', 'tasks' => 1, 'in_progress' => 0], $result);
        self::assertSame([['content' => 'Ship', 'status' => 'pending']], $this->list->tasks('conv-1'));
        self::assertSame([], $this->list->tasks('another'), 'a list belongs to its conversation');
    }

    public function testAnEmptyListClearsIt(): void
    {
        $this->tool->call(['todos' => [['content' => 'A', 'status' => 'pending']]]);
        $this->tool->call(['todos' => []]);

        self::assertSame([], $this->list->tasks('conv-1'));
        self::assertSame(['conversation' => 'conv-1', 'tasks' => []], $this->list->takeFresh());
    }

    public function testTheTextIsSanitizedAndTrimmed(): void
    {
        $this->tool->call(['todos' => [['content' => "  \e[31mRed\e[0m task\x07 ", 'status' => 'pending'], ['content' => str_repeat('x', 400), 'status' => 'pending']]]);

        $tasks = $this->list->tasks('conv-1');
        self::assertStringNotContainsString("\e", $tasks[0]['content']);
        self::assertStringNotContainsString("\x07", $tasks[0]['content']);
        self::assertSame(300, mb_strlen($tasks[1]['content']));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testMalformedInputIsRefused(array $arguments): void
    {
        $this->expectException(ToolCallException::class);

        $this->tool->call($arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'no list' => [[]];
        yield 'not a list' => [['todos' => 'x']];
        yield 'too many' => [['todos' => array_fill(0, 51, ['content' => 'a', 'status' => 'pending'])]];
        yield 'no content' => [['todos' => [['content' => ' ', 'status' => 'pending']]]];
        yield 'unknown status' => [['todos' => [['content' => 'a', 'status' => 'blocked']]]];
    }

    public function testAFreshListIsTakenOnce(): void
    {
        $this->tool->call(['todos' => [['content' => 'A', 'status' => 'pending']]]);

        self::assertNotNull($this->list->takeFresh());
        self::assertNull($this->list->takeFresh());
    }
}
