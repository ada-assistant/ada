<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tool;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tool\Shell\BackgroundTask;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\ProcessGroup;
use Ada\Cli\Tool\ShellKill;
use Ada\Cli\Tool\ShellOutput;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class BackgroundTasksTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private ConversationHandle $conversation;
    private BackgroundTasks $tasks;
    private ShellRun $shell;
    private string $auditPath;

    protected function setUp(): void
    {
        $this->createWorkspace();
        $this->auditPath = sys_get_temp_dir().'/ada-cli-tasks-audit-'.bin2hex(random_bytes(4)).'.jsonl';
        $this->conversation = new ConversationHandle();
        $this->conversation->set('conv-1');
        $group = ProcessGroup::detect();
        $this->tasks = new BackgroundTasks($this->conversation, $group, auditLog: new AuditLog($this->auditPath), sessionId: 'session-1');
        $this->shell = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox(), $group, $this->tasks);
    }

    protected function tearDown(): void
    {
        $this->tasks->killAll();
        @unlink($this->auditPath);
    }

    public function testACommandStartedInTheBackgroundAnswersAtOnceAndItsOutputIsReadOnce(): void
    {
        $started = json_decode($this->shell->call(['command' => 'echo hello; echo oops >&2', 'background' => true]), true);

        self::assertTrue($started['background']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $started['task_id']);
        $this->waitForEnd($started['task_id']);

        $first = $this->tasks->readNew($started['task_id']);
        self::assertSame('exited', $first['status']);
        self::assertSame(0, $first['exit_code']);
        self::assertStringContainsString('hello', $first['output']);
        self::assertStringContainsString('oops', $first['output']);

        self::assertSame('', $this->tasks->readNew($started['task_id'])['output']);
    }

    public function testALongRunningCommandReportsRunningAndSeesNewOutputOnTheNextRead(): void
    {
        $id = $this->start('echo first; sleep 1; echo second; sleep 30');

        $this->waitForOutput($id, 'first');
        self::assertSame('running', $this->tasks->readNew($id)['status']);
        $this->waitForOutput($id, 'second');
    }

    public function testTheRingKeepsTheEndAndCountsWhatItDroppedBeforeTheModelReadIt(): void
    {
        $task = new BackgroundTask('id', 'conv-1', 'x', '.', new \Symfony\Component\Process\Process(['true']), null, '/nonexistent', 0.0);

        $task->append(str_repeat('a', BackgroundTask::BUFFER_BYTES));
        $task->append('tail');
        $read = $task->readNew();

        self::assertSame(4, $read['omitted']);
        self::assertSame(BackgroundTask::BUFFER_BYTES, \strlen($read['output']));
        self::assertStringEndsWith('tail', $read['output']);
        self::assertSame(['output' => '', 'omitted' => 0], $task->readNew());
        self::assertSame('tail', $task->tail(4));
    }

    public function testAtMostFourRunAtOnce(): void
    {
        for ($i = 0; $i < BackgroundTasks::MAX_RUNNING; ++$i) {
            $this->start('sleep 30');
        }

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('already running');
        $this->shell->call(['command' => 'sleep 30', 'background' => true]);
    }

    public function testTheFinishedOnesAreForgottenPastASixteenth(): void
    {
        $ids = [];
        for ($i = 0; $i < BackgroundTasks::MAX_FINISHED + 3; ++$i) {
            $ids[] = $id = $this->start('true');
            $this->waitForEnd($id);
        }
        $this->start('sleep 30');

        self::assertCount(BackgroundTasks::MAX_FINISHED + 1, $this->tasks->all());
        $this->expectException(ToolCallException::class);
        $this->tasks->readNew($ids[0]);
    }

    public function testATaskBelongsToItsConversation(): void
    {
        $id = $this->start('sleep 30');
        $this->conversation->set('conv-2');

        self::assertSame([], $this->tasks->all());
        try {
            $this->tasks->readNew($id);
            self::fail('another conversation must not read the task');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('Unknown task', $e->getMessage());
        }
        try {
            $this->tasks->kill($id);
            self::fail('another conversation must not kill the task');
        } catch (ToolCallException) {
        }
        self::assertSame(1, $this->tasks->runningCount());

        $this->conversation->set('conv-1');
        self::assertCount(1, $this->tasks->all());
    }

    public function testKillingATaskTakesItsChildrenAlongAndSaysSo(): void
    {
        if (!ProcessGroup::detect()->isAvailable()) {
            self::markTestSkipped('No process group launcher (setsid or perl) here.');
        }

        $id = $this->start('sleep 300 & echo $!; wait');
        $child = (int) trim($this->waitForOutput($id, "\n"));
        self::assertTrue(ProcessGroupTest::isAlive($child));

        $killed = $this->tasks->kill($id);

        self::assertSame('killed', $killed['status']);
        self::assertFalse(ProcessGroupTest::isAlive($child));
        self::assertSame(0, $this->tasks->runningCount());
        // idempotent
        self::assertSame('killed', $this->tasks->kill($id)['status']);
    }

    public function testKillAllStopsEverythingAndTheTemporaryDirectoriesGo(): void
    {
        $id = $this->start('echo $TMPDIR; sleep 30');
        $tmp = trim($this->waitForOutput($id, "\n"));
        self::assertDirectoryExists($tmp);
        $this->start('sleep 30');

        $this->tasks->killAll();

        self::assertSame(0, $this->tasks->runningCount());
        self::assertDirectoryDoesNotExist($tmp);
    }

    public function testTheEndOfATaskIsAuditedWithItsCommandNeverItsOutput(): void
    {
        $id = $this->start('echo top-secret-output');
        $this->waitForEnd($id);

        $line = (string) file_get_contents($this->auditPath);
        self::assertStringContainsString('"tool":"shell_task"', $line);
        self::assertStringContainsString($id.' echo top-secret-output', $line);
        self::assertSame(1, substr_count($line, 'top-secret-output'));
    }

    public function testTheModelToolsReadAndStopATask(): void
    {
        $output = new ShellOutput($this->tasks);
        $kill = new ShellKill($this->tasks);
        self::assertTrue($output->readOnly());
        self::assertFalse($kill->readOnly());

        $id = $this->start('echo up; sleep 30');
        $this->waitForOutput($id, 'up');
        // waitForOutput consumed it: only what comes next is new
        $again = json_decode($output->call(['task_id' => $id]), true);
        self::assertSame('running', $again['status']);

        $stopped = json_decode($kill->call(['task_id' => $id]), true);
        self::assertSame('killed', $stopped['status']);
        self::assertSame($id, $stopped['task_id']);
    }

    public function testBackgroundNeedsARegistry(): void
    {
        $shell = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), new NoSandbox());

        $this->expectException(ToolCallException::class);
        $shell->call(['command' => 'sleep 1', 'background' => true]);
    }

    private function start(string $command): string
    {
        return json_decode($this->shell->call(['command' => $command, 'background' => true]), true)['task_id'];
    }

    private function waitForEnd(string $id): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $this->tasks->poll();
            if ('running' !== $this->tasks->state($this->tasks->find($id))['status']) {
                return;
            }
            usleep(20_000);
        }
        self::fail('the task did not end');
    }

    // reads (and so consumes) until $needle shows up
    private function waitForOutput(string $id, string $needle): string
    {
        $seen = '';
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $seen .= $this->tasks->readNew($id)['output'];
            if (str_contains($seen, $needle)) {
                return $seen;
            }
            usleep(20_000);
        }
        self::fail(\sprintf('"%s" never showed up, got "%s"', $needle, $seen));
    }
}
