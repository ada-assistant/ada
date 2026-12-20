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

namespace App\Tool\Schedule;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Schedule\ScheduledRunScope;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool(
    'task_note_save',
    description: 'Scheduled task only: replace the task\'s notebook with what its next run should remember (4,000 characters max).',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.task_note_save', 'lucide:notebook-pen', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false, temporary: false)],
)]
final readonly class TaskNoteSaveTool
{
    public function __construct(private ScheduledRunScope $scope)
    {
    }

    /**
     * @param string $content the whole notebook: it replaces the previous one; empty to clear it
     */
    public function __invoke(string $content): string
    {
        if (!$this->scope->allowsNote()) {
            return ToolOutput::encode(['saved' => false, 'error' => 'This task has no notebook.']);
        }

        $this->scope->saveNote($content);

        return ToolOutput::encode(['saved' => true, 'characters' => mb_strlen((string) $this->scope->note())]);
    }
}
