<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * Tool calls in the conversation: a line per call, from the start of the call to its result.
 */
final class ChatScreenToolsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testALocalToolShowsItsTargetAndItsResult(): void
    {
        $h = $this->connected();
        $h->submit('look');

        $h->session->emitToolCall('fs_read', ['path' => 'src/Foo.php'], json_encode(['total_lines' => 3, 'content' => "a\nb\nc"], \JSON_THROW_ON_ERROR));
        $h->tick(2);

        self::assertStringContainsString('⏺ fs_read(src/Foo.php)', $h->screen());
        self::assertStringContainsString('└ 3 lines · 12 ms', $h->screen());
    }

    public function testTheCallsOfASubTaskFoldIntoOneLine(): void
    {
        $h = $this->connected();
        $h->submit('where is X handled?');

        $h->session->emitToolCall('fs_search', ['pattern' => 'X'], '{"matches":[]}', inSubtask: true);
        $h->session->emitToolCall('fs_read', ['path' => 'src/Foo.php'], '{"total_lines":3,"content":"a"}', inSubtask: true);
        $h->session->emitToolStarted('fs_read', ['path' => 'src/Bar.php'], inSubtask: true);
        $h->tick(5);

        self::assertStringContainsString('⏺ sub-task(fs_read(src/Bar.php))', $h->screen());
        self::assertStringNotContainsString('⏺ fs_search', $h->screen());

        $h->session->emitToolFinished('fs_read', ['path' => 'src/Bar.php'], '{"total_lines":3,"content":"a"}', inSubtask: true);
        $h->tick(2);
        self::assertStringContainsString('⏺ sub-task(3 calls · 36 ms)', $h->screen());

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString('└ 3 calls · 36 ms', $h->screen());
        self::assertStringNotContainsString('fs_read(src/Foo.php)', $h->screen());
    }

    public function testCtrlOListsTheCallsOfTheSubTaskAndHidesThemAgain(): void
    {
        $h = $this->connected();
        $h->submit('explore');
        $h->session->emitToolCall('fs_read', ['path' => 'src/Foo.php'], '{"total_lines":3,"content":"a"}', inSubtask: true);
        $h->tick(3);

        $h->ctrlO();
        $h->tick();
        self::assertStringContainsString('fs_read(src/Foo.php)', $h->screen());

        $h->ctrlO();
        $h->tick();
        self::assertStringNotContainsString('fs_read(src/Foo.php)', $h->screen());
    }

    public function testASubTaskThatFailedACallSaysSo(): void
    {
        $h = $this->connected();
        $h->submit('explore');
        $h->session->emitToolCall('fs_read', ['path' => '../secret'], 'path outside the workspace', isError: true, inSubtask: true);
        $h->tick(3);

        self::assertStringContainsString('1 call, 1 failed', $h->screen());
    }

    public function testACallOutsideASubTaskStaysOnItsOwnLine(): void
    {
        $h = $this->connected();
        $h->submit('look');
        $h->session->emitToolCall('fs_read', ['path' => 'src/Foo.php'], '{"total_lines":3,"content":"a"}');
        $h->tick(3);

        self::assertStringContainsString('⏺ fs_read(src/Foo.php)', $h->screen());
        self::assertStringNotContainsString('sub-task', $h->screen());
    }

    public function testAFailedLocalToolShowsItsError(): void
    {
        $h = $this->connected();
        $h->submit('look');

        $h->session->emitToolCall('fs_read', ['path' => '../secret'], 'path outside the workspace', isError: true);
        $h->tick(2);

        self::assertStringContainsString('⏺ fs_read(../secret)', $h->screen());
        self::assertStringContainsString('└ error: path outside the workspace', $h->screen());
    }

    public function testTheStartIsPaintedBeforeTheToolHasReturned(): void
    {
        $h = $this->connected();
        $h->submit('run it');
        $h->drain();

        $h->session->emitToolStarted('shell_run', ['command' => 'sleep 5']);
        // straight to the session, not through a tick: only a render forced by the start can have
        // written to the terminal
        $h->session->pump();

        self::assertStringContainsString('shell_run(sleep 5)', $h->drain());
        self::assertStringNotContainsString('└', $h->drain());
    }

    public function testTheLastLinesOfARunningCommandArePaintedAtMostEveryHundredMilliseconds(): void
    {
        $h = $this->connected();
        $h->submit('run it');
        $h->session->emitToolStarted('shell_run', ['command' => 'make']);
        $h->session->pump();
        $h->drain();

        $h->session->emitToolProgress('shell_run', ['command' => 'make'], ['compiling']);
        $h->session->pump();
        self::assertStringContainsString('compiling', $h->drain());

        // the block is up to date, the terminal is not: a paint came less than 100 ms ago
        $h->session->emitToolProgress('shell_run', ['command' => 'make'], ['compiling', 'linking']);
        $h->session->pump();
        self::assertStringNotContainsString('linking', $h->drain());

        $h->clock->advance(0.2);
        $h->session->emitToolProgress('shell_run', ['command' => 'make'], ['compiling', 'linking', 'done']);
        $h->session->pump();
        self::assertStringContainsString('done', $h->drain());
    }

    public function testAServerToolIsRunningUntilTheEventStopsNamingIt(): void
    {
        $h = $this->connected();
        $h->submit('search');

        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '', 'tool' => ['name' => 'web_search', 'label' => 'Web search', 'icon' => 'x']]);
        self::assertStringContainsString('⏺ Web search', $h->screen());
        self::assertStringNotContainsString('✓ Web search', $h->screen());

        $h->emit(['type' => 'assistant_update', 'stream_id' => 's1', 'content' => 'Found it', 'tool' => null]);

        self::assertStringContainsString('✓ Web search', $h->screen());
        self::assertSame(1, substr_count($h->screen(), 'Web search'));
    }

    public function testADeviceToolHasNoServerSideLine(): void
    {
        $h = $this->connected();
        $h->submit('look');

        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '', 'tool' => ['name' => 'device_test-device_fs_read', 'label' => 'Read a file', 'icon' => 'x']]);

        // the activity label under the transcript stays; the transcript gets no line of its own
        self::assertStringContainsString('Using Read a file…', $h->screen());
        self::assertStringNotContainsString('⏺', $h->screen());
        self::assertStringNotContainsString('✓', $h->screen());
    }

    public function testAServerToolStillRunningWhenTheTurnEndsIsClosed(): void
    {
        $h = $this->connected();
        $h->submit('search');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => '', 'tool' => ['name' => 'web_search', 'label' => 'Web search', 'icon' => 'x']]);

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString('✓ Web search', $h->screen());
    }

    public function testToolLinesStayAboveTheAnswerBeingStreamed(): void
    {
        $h = $this->connected();
        $h->submit('look');
        $h->emit(['type' => 'assistant_start', 'stream_id' => 's1', 'content' => 'Let me look.']);

        $h->session->emitToolCall('fs_read', ['path' => 'a.txt'], json_encode(['total_lines' => 1], \JSON_THROW_ON_ERROR));
        $h->tick(2);

        $screen = $h->screen();
        self::assertLessThan(strpos($screen, 'Let me look.'), strpos($screen, 'fs_read(a.txt)'));
    }

    public function testTheTurnEndsWithARecapOfTheFilesItChanged(): void
    {
        $h = $this->connected();
        $h->submit('refactor');

        $h->session->emitToolCall('fs_edit', ['path' => 'src/A.php'], json_encode(['replacements' => 1, 'added' => 10, 'removed' => 2], \JSON_THROW_ON_ERROR));
        $h->session->emitToolCall('fs_edit', ['path' => 'src/A.php'], json_encode(['replacements' => 1, 'added' => 5, 'removed' => 0], \JSON_THROW_ON_ERROR));
        $h->session->emitToolCall('fs_write', ['path' => 'tests/ATest.php'], json_encode(['bytes_written' => 9, 'added' => 25, 'removed' => 0], \JSON_THROW_ON_ERROR));
        $h->tick(8);
        self::assertStringNotContainsString('Changed', $h->screen(), 'nothing before the turn ends');

        $h->emit(['type' => 'turn_complete']);

        self::assertStringContainsString('Changed 2 files (+40 −2): src/A.php, tests/ATest.php', $h->screen());
    }

    public function testTheRecapAlsoClosesAStoppedTurnAndIsNotRepeated(): void
    {
        $h = $this->connected();
        $h->submit('refactor');
        $h->session->emitToolCall('fs_delete', ['path' => 'old.php'], json_encode(['path' => 'old.php', 'deleted' => 1], \JSON_THROW_ON_ERROR));
        $h->tick(3);

        $h->esc();
        $h->esc();
        $h->emit(['type' => 'turn_complete']);

        self::assertSame(1, substr_count($h->screen(), 'Changed 1 file: old.php'));
    }

    public function testNoRecapWithoutAWriteOrWhenTheWriteFailed(): void
    {
        $h = $this->connected();
        $h->submit('look');
        $h->session->emitToolCall('fs_read', ['path' => 'a.txt'], json_encode(['total_lines' => 1], \JSON_THROW_ON_ERROR));
        $h->session->emitToolCall('fs_edit', ['path' => 'a.txt'], 'old_string not found', isError: true);
        $h->tick(4);

        $h->emit(['type' => 'turn_complete']);

        self::assertStringNotContainsString('Changed', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();

        return TuiHarness::boot($this->root)->connect();
    }
}
