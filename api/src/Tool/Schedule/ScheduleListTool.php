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

use App\Ai\ConversationContext;
use App\Entity\ScheduledTask;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool(
    'schedule_list',
    description: 'List the user\'s scheduled tasks with their ids and next run times.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.schedule_check', 'lucide:calendar-clock', PolicyDecision::ALLOW, ToolDisclosure::SKILL, ToolMetadata::PERSONAL, temporary: false)],
)]
final readonly class ScheduleListTool
{
    public function __construct(
        private ConversationContext $conversationContext,
        private ScheduledTaskRepository $taskRepository,
        private TriggerConfigurator $triggers,
    ) {
    }

    public function __invoke(): string
    {
        $owner = $this->conversationContext->requireOwner();

        $tasks = $this->taskRepository->findByOwner($owner);

        $list = array_map(fn (ScheduledTask $t): array => [
            'id' => $t->getId(),
            'title' => $t->getTitle(),
            'prompt' => $t->getPrompt(),
            'trigger' => $t->getTriggerType()->value,
            'recurring' => $t->isRecurring(),
            'cron' => $t->getCronExpression(),
            'run_at' => $t->getRunAt()?->format(\DateTimeInterface::ATOM),
            'timezone' => $t->getTimezone(),
            'notify' => $t->getNotifyMode()->value,
            'remember' => $t->isRemember(),
            'ends_at' => $t->getEndsAt()?->setTimezone(new \DateTimeZone($t->getTimezone()))->format('Y-m-d'),
            'active' => $t->isActive(),
            'next_run_at' => $t->getNextRunAt()?->format(\DateTimeInterface::ATOM),
            'last_run_at' => $t->getLastRunAt()?->format(\DateTimeInterface::ATOM),
            ...$this->triggers->describe($t),
        ], $tasks);

        return ToolOutput::encode(['tasks' => $list]);
    }
}
