<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Tasks;

use Ada\Cli\Tool\Shell\BackgroundTask;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Ada\Cli\Tool\Shell\TaskStatus;
use Ada\Cli\Tui\Completion\Completion;
use Ada\Cli\Tui\Prompt\PickerPrompt;
use Ada\Cli\Tui\Prompt\PromptController;
use Ada\Cli\Tui\Shell\ShellPassthroughController;
use Ada\Cli\Tui\TerminalText;
use Ada\Cli\Tui\Transcript\Transcript;

/**
 * `/tasks`: the commands the model left running in the background, their output, and a way to stop
 * them. Looking never moves what `shell_output` will say next; stopping is the person's own act, so
 * it asks nothing.
 */
final readonly class TasksController
{
    private const int OUTPUT_CHARS = 4_000;
    private const int LABEL_CHARS = 70;

    public function __construct(
        private ?BackgroundTasks $tasks,
        private PromptController $prompts,
        private Completion $completion,
        private Transcript $transcript,
    ) {
    }

    public function show(string $argument = ''): void
    {
        if (null === $this->tasks) {
            $this->transcript->addError('✗ No shell here: background tasks need a shell (see /doctor).');

            return;
        }

        $tasks = $this->tasks->all();
        if ([] === $tasks) {
            $this->transcript->addSystem('_No background task._');

            return;
        }

        $items = [];
        foreach ($tasks as $task) {
            $items[] = ['value' => $task->id, 'label' => $this->label($task), 'description' => $this->describe($task)];
        }

        $this->completion->close();
        $this->prompts->open(new PickerPrompt('Background tasks — pick one:', $items, function (string $id): void {
            $this->actions($id);
        }));
    }

    private function actions(string $id): void
    {
        $task = $this->find($id);
        if (null === $task) {
            return;
        }

        $items = [['value' => 'output', 'label' => 'Show its latest output']];
        if ($task->isRunning()) {
            $items[] = ['value' => 'kill', 'label' => 'Stop it and what it started'];
        }

        $this->prompts->open(new PickerPrompt($this->label($task), $items, function (string $action) use ($id): void {
            $task = $this->find($id);
            if (null === $task) {
                return;
            }

            if ('kill' === $action) {
                $this->tasks?->stop($task);
                $this->transcript->addSystem('_Task stopped._');

                return;
            }

            $output = trim($task->tail(self::OUTPUT_CHARS));
            $this->transcript->addSystem('' === $output
                ? '_Nothing printed yet._'
                : ShellPassthroughController::block($output));
        }));
    }

    private function find(string $id): ?BackgroundTask
    {
        foreach ($this->tasks?->all() ?? [] as $task) {
            if ($task->id === $id) {
                return $task;
            }
        }

        $this->transcript->addError('✗ That task is gone.');

        return null;
    }

    private function label(BackgroundTask $task): string
    {
        $command = TerminalText::sanitize(trim((string) strtok($task->command, "\n")));

        return mb_strlen($command) > self::LABEL_CHARS ? mb_substr($command, 0, self::LABEL_CHARS - 1).'…' : $command;
    }

    private function describe(BackgroundTask $task): string
    {
        $seconds = (int) round($task->seconds(microtime(true)));

        return match ($task->status()) {
            TaskStatus::Running => \sprintf('running · %ds', $seconds),
            TaskStatus::Exited => \sprintf('exit %s · %ds', $task->exitCode() ?? '?', $seconds),
            TaskStatus::Killed => \sprintf('stopped · %ds', $seconds),
        };
    }
}
