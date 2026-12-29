<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Shell;

use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditDecision;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Tool\ShellRun;
use Ada\Cli\Tool\ToolCallException;
use Symfony\Component\Process\Process;

/**
 * The commands `shell_run` left running (`background: true`) in this `ada` process. In memory only:
 * nothing outlives `ada`, which kills every group on its way out (killAll(), and the destructor as
 * a net). A task belongs to the conversation that started it; any other id, a foreign one included,
 * is "unknown task" — the id is random, so it cannot be guessed from another conversation.
 *
 * Nothing runs by itself: poll() empties the pipes (called on every tick of the session), and a
 * task whose pipe nobody reads would stall once the kernel's buffer is full.
 */
final class BackgroundTasks
{
    public const int MAX_RUNNING = 4;
    public const int MAX_FINISHED = 16;

    /** @var array<string, BackgroundTask> */
    private array $tasks = [];

    public function __construct(
        private readonly ConversationHandle $conversation,
        private readonly ProcessGroup $group,
        private readonly Clock $clock = new SystemClock(),
        private readonly ?AuditLog $auditLog = null,
        private readonly ?string $sessionId = null,
    ) {
    }

    public function __destruct()
    {
        $this->killAll();
    }

    public function start(Process $process, string $command, string $cwd, string $tmp): BackgroundTask
    {
        $this->poll();
        if ($this->runningCount() >= self::MAX_RUNNING) {
            ShellRun::removeDirectory($tmp);

            throw ToolCallException::because(\sprintf('%d background tasks are already running: kill one (shell_kill) or wait for it to end.', self::MAX_RUNNING));
        }

        // the output goes straight to the task: read back from the process and then cleared, what arrived in between was lost
        $early = '';
        $write = static function (string $data) use (&$early): void {
            $early .= $data;
        };
        try {
            $process->disableOutput();
            $process->start(static function (string $type, string $data) use (&$write): void {
                $write($data);
            });
        } catch (\Throwable $e) {
            ShellRun::removeDirectory($tmp);

            throw ToolCallException::because('The command could not be started: '.$e->getMessage());
        }

        $task = new BackgroundTask(bin2hex(random_bytes(6)), $this->conversation->uuid() ?? '', $command, $cwd, $process, $process->getPid(), $tmp, $this->clock->now());
        $task->append($early);
        $write = $task->append(...);
        $this->tasks[$task->id] = $task;
        $this->prune();

        return $task;
    }

    public function poll(): void
    {
        foreach ($this->tasks as $task) {
            // asking the process is what reads its pipes, the last bytes included once it has ended
            if ($task->isRunning() && !$task->process->isRunning()) {
                $this->finish($task, TaskStatus::Exited);
            }
        }
    }

    public function find(string $id): BackgroundTask
    {
        $task = $this->tasks[$id] ?? null;
        if (null === $task || $task->conversation !== ($this->conversation->uuid() ?? '')) {
            throw ToolCallException::because('Unknown task: it may have ended long ago, or belong to another conversation. The running ones are listed by /tasks.');
        }

        return $task;
    }

    /**
     * What the model has not read yet, and the state of the task.
     *
     * @return array<string, mixed>
     */
    public function readNew(string $id): array
    {
        $this->poll();
        $task = $this->find($id);

        return $this->state($task) + $task->readNew();
    }

    /**
     * @return array<string, mixed>
     */
    public function kill(string $id): array
    {
        $task = $this->find($id);
        $this->stop($task);

        return $this->state($task) + $task->readNew();
    }

    /**
     * @return list<BackgroundTask> the current conversation's, oldest first
     */
    public function all(): array
    {
        $this->poll();
        $uuid = $this->conversation->uuid() ?? '';

        return array_values(array_filter($this->tasks, static fn (BackgroundTask $task): bool => $task->conversation === $uuid));
    }

    public function runningCount(): int
    {
        return \count(array_filter($this->tasks, static fn (BackgroundTask $task): bool => $task->isRunning()));
    }

    public function stop(BackgroundTask $task): void
    {
        if (!$task->isRunning()) {
            return;
        }

        $this->group->terminate($task->process, $task->pgid);
        $task->process->isRunning();
        $this->finish($task, TaskStatus::Killed);
    }

    public function killAll(): void
    {
        foreach ($this->tasks as $task) {
            $this->stop($task);
        }
    }

    /**
     * @return array{task_id: string, command: string, status: string, exit_code: ?int, running_seconds: int}
     */
    public function state(BackgroundTask $task): array
    {
        return [
            'task_id' => $task->id,
            'command' => $task->command,
            'status' => $task->status()->value,
            'exit_code' => $task->exitCode(),
            'running_seconds' => (int) round($task->seconds($this->clock->now())),
        ];
    }

    // Symfony\Process keeps everything it read: clearing it is what bounds the memory
    private function finish(BackgroundTask $task, TaskStatus $status): void
    {
        $now = $this->clock->now();
        $task->end($status, $task->process->getExitCode(), $now);
        ShellRun::removeDirectory($task->tmp);
        $this->auditLog?->record($task->conversation, 'shell_task', ApprovalLedger::fingerprint(['task_id' => $task->id]), AuditDecision::Executed, $task->seconds($now) * 1000, $task->id.' '.$task->command, $this->sessionId);
    }

    private function prune(): void
    {
        $finished = array_filter($this->tasks, static fn (BackgroundTask $task): bool => !$task->isRunning());
        foreach (\array_slice(array_keys($finished), 0, max(0, \count($finished) - self::MAX_FINISHED)) as $id) {
            unset($this->tasks[$id]);
        }
    }
}
