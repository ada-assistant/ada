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
    'task_stay_silent',
    description: 'Scheduled task only: when nothing is worth reporting, call this with a one-line reason instead of writing a result.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.task_stay_silent', 'lucide:moon', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::WEB_ONLY, subagent: false, temporary: false)],
)]
final readonly class TaskStaySilentTool
{
    public function __construct(private ScheduledRunScope $scope)
    {
    }

    /**
     * @param string $reason one short line, read later in the task history, saying what you found, e.g. "Lyon 9 °C, under the 35 °C threshold" (not that the run is over)
     */
    public function __invoke(string $reason): string
    {
        if (!$this->scope->allowsSilence()) {
            return ToolOutput::encode(['silent' => false, 'error' => 'This task is not set to stay silent: write the result.']);
        }

        $this->scope->staySilent($reason);

        // the answer that follows a tool result is the next thing the model writes: say what is expected of it
        return ToolOutput::encode(['silent' => true, 'next' => 'Recorded. The run is over: end your turn now without writing any text.']);
    }
}
