<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use PHPUnit\Framework\TestCase;

final class ChatScreenTasksTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private ?BackgroundTasks $tasks = null;

    protected function tearDown(): void
    {
        $this->tasks?->killAll();
    }

    public function testWithNothingRunningTheListSaysSo(): void
    {
        $h = $this->connected();

        $h->submit('/tasks');

        self::assertStringContainsString('No background task.', $h->screen());
    }

    public function testTheListShowsTheTasksAndTheStatusBarCountsThem(): void
    {
        $h = $this->connected();
        $this->start($h, 'sleep 30 # dev server');

        $h->tick();
        self::assertStringContainsString('1 background task', $h->screen());

        $h->submit('/tasks');
        self::assertStringContainsString('sleep 30 # dev server', $h->screen());
        self::assertStringContainsString('running', $h->screen());
    }

    public function testAPickedTaskShowsItsLatestOutputWithoutConsumingWhatTheModelWillRead(): void
    {
        $h = $this->connected();
        $id = $this->start($h, 'echo from-the-task; sleep 30');
        $this->waitFor(static fn (): bool => str_contains((string) json_encode($h->runtime->tasks?->all()[0]->tail(100)), 'from-the-task'));

        $h->submit('/tasks');
        $h->enter();
        $h->enter();

        self::assertStringContainsString('from-the-task', $h->screen());
        self::assertStringContainsString('from-the-task', $this->tasks?->readNew($id)['output'] ?? '');
    }

    public function testAPickedTaskCanBeStopped(): void
    {
        $h = $this->connected();
        $this->start($h, 'sleep 30');

        $h->submit('/tasks');
        $h->enter();
        $h->down()->enter();

        self::assertStringContainsString('Task stopped.', $h->screen());
        self::assertSame(0, $this->tasks?->runningCount());

        $h->tick();
        self::assertStringNotContainsString('background task', $h->screen());
    }

    private function connected(): TuiHarness
    {
        $this->createWorkspace();
        $h = TuiHarness::boot($this->root, withTools: true, readOnly: false, sandbox: new NoSandbox())->connect();
        $h->runtime->conversationHandle->set('conv-1');
        $this->tasks = $h->runtime->tasks;

        return $h;
    }

    private function start(TuiHarness $h, string $command): string
    {
        $shell = $h->runtime->registry->find('shell_run');
        self::assertNotNull($shell);

        return json_decode($shell->call(['command' => $command, 'background' => true]), true)['task_id'];
    }

    private function waitFor(\Closure $condition): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $this->tasks?->poll();
            if ($condition()) {
                return;
            }
            usleep(20_000);
        }
        self::fail('the condition never held');
    }
}
