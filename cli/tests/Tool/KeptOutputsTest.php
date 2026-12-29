<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\KeptOutputs;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellOutput;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class KeptOutputsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private ConversationHandle $conversation;
    private ShellRun $run;
    private ShellOutput $output;

    public function testACutResultNamesItsFullOutputWhichIsReadByLinesOrBySearch(): void
    {
        $this->boot();

        $result = json_decode($this->run->call(['command' => 'for i in $(seq 1 3000); do echo "line $i"; done; echo "FAILED: the one that matters" >&2; yes e | head -c 9000 >&2']), true);

        self::assertTrue($result['truncated']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $result['output_id']);
        self::assertStringContainsString('shell_output', $result['full_output']);

        $page = json_decode($this->output->call(['output_id' => $result['output_id'], 'offset' => 1500, 'limit' => 3]), true);
        self::assertSame(3000, $page['total_lines']);
        self::assertSame("1500: line 1500\n1501: line 1501\n1502: line 1502", $page['lines']);
        self::assertTrue($page['more']);

        $found = json_decode($this->output->call(['output_id' => $result['output_id'], 'stream' => 'stderr', 'search' => 'failed']), true);
        self::assertSame(1, $found['matching_lines']);
        self::assertSame('1: FAILED: the one that matters', $found['lines']);
        self::assertFalse($found['more']);

        $second = json_decode($this->output->call(['output_id' => $result['output_id'], 'search' => 'line 29', 'offset' => 2, 'limit' => 2]), true);
        self::assertSame(111, $second['matching_lines']);
        self::assertSame("290: line 290\n291: line 291", $second['lines']);
        self::assertTrue($second['more']);
    }

    public function testAResultThatFitsKeepsNothing(): void
    {
        $this->boot();

        $result = json_decode($this->run->call(['command' => 'echo short']), true);

        self::assertFalse($result['truncated']);
        self::assertArrayNotHasKey('output_id', $result);
    }

    public function testOnlyTheLastOutputsOfTheConversationThatRanThemAreRead(): void
    {
        $this->boot();
        $kept = new KeptOutputs($this->conversation);
        $first = $kept->keep('a', '');
        for ($i = 0; $i < KeptOutputs::MAX_KEPT; ++$i) {
            $last = $kept->keep("b\nc", '');
        }

        self::assertSame(2, $kept->read($last, 'stdout', 1, null, null)['total_lines']);
        self::assertSame(0, $kept->read($last, 'stderr', 1, null, null)['total_lines']);

        foreach ([[$first, 'conv-1'], [$last, 'conv-2'], ['nope', 'conv-1']] as [$id, $conversation]) {
            $this->conversation->set($conversation);
            try {
                $kept->read($id, 'stdout', 1, null, null);
                self::fail('Expected a refusal for '.$id);
            } catch (ToolCallException $e) {
                self::assertStringContainsString('No output is kept', $e->getMessage());
            }
        }
    }

    public function testALongLineIsClippedAndBothIdsTogetherAreRefused(): void
    {
        $this->boot();
        $kept = new KeptOutputs($this->conversation);
        $id = $kept->keep(str_repeat('x', 5_000), '');

        self::assertLessThan(500, \strlen($kept->read($id, 'stdout', 1, null, null)['lines']));

        $this->expectException(ToolCallException::class);
        $this->output->call(['output_id' => $id, 'task_id' => 'abc']);
    }

    private function boot(): void
    {
        $this->createWorkspace();
        $this->conversation = new ConversationHandle();
        $this->conversation->set('conv-1');
        $kept = new KeptOutputs($this->conversation);
        $this->run = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox(), kept: $kept);
        $this->output = new ShellOutput(new BackgroundTasks($this->conversation, ProcessGroup::detect()), $kept);
    }
}
