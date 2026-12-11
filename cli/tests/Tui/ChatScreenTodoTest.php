<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class ChatScreenTodoTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheTaskListShowsUnderTheTranscriptAndUpdatesInPlace(): void
    {
        $h = $this->connected();

        $h->session->emitTodos([['content' => 'Read the code', 'status' => 'done'], ['content' => 'Fix the bug', 'status' => 'in_progress'], ['content' => 'Add a test', 'status' => 'pending']]);
        $h->tick();

        self::assertStringContainsString('Tasks 1/3', $h->screen());
        self::assertStringContainsString('☑ Read the code', $h->screen());
        self::assertStringContainsString('◐ Fix the bug', $h->screen());
        self::assertStringContainsString('☐ Add a test', $h->screen());

        $h->session->emitTodos([['content' => 'Read the code', 'status' => 'done'], ['content' => 'Fix the bug', 'status' => 'done'], ['content' => 'Add a test', 'status' => 'in_progress']]);
        $h->tick();

        self::assertStringContainsString('Tasks 2/3', $h->screen());
        self::assertSame(1, substr_count($h->screen(), 'Tasks '));
    }

    public function testAnEmptyListHidesThePanel(): void
    {
        $h = $this->connected();
        $h->session->emitTodos([['content' => 'Only task', 'status' => 'pending']]);
        $h->tick();
        self::assertStringContainsString('Only task', $h->screen());

        $h->session->emitTodos([]);
        $h->tick();

        self::assertStringNotContainsString('Only task', $h->screen());
        self::assertStringNotContainsString('Tasks 0', $h->screen());
    }

    public function testANewConversationClearsThePanel(): void
    {
        $h = $this->connected();
        $h->session->emitTodos([['content' => 'Old task', 'status' => 'pending']]);
        $h->tick();

        $h->submit('/new');

        self::assertStringNotContainsString('Old task', $h->screen());
    }

    public function testTerminalControlsInATaskNeverReachTheScreen(): void
    {
        $h = $this->connected();
        $h->session->emitTodos([['content' => "evil\e[2Jtask", 'status' => 'pending']]);
        $h->tick();

        self::assertStringContainsString('evil[2Jtask', $h->screen(), 'the escape byte goes, the rest is plain text');
        self::assertStringNotContainsString("\e", $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}
