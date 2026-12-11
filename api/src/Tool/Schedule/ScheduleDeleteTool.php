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
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Repository\ScheduledTaskRepository;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;

#[AsTool(
    'schedule_delete',
    description: 'Delete a scheduled task. Get the id from schedule_list.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.schedule_delete', 'lucide:calendar-clock', PolicyDecision::ASK_USER, ToolDisclosure::SKILL, ToolMetadata::WEB_ONLY, sticky: true, temporary: false)],
)]
final readonly class ScheduleDeleteTool
{
    public function __construct(
        private ConversationContext $conversationContext,
        private ScheduledTaskRepository $taskRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(int $id): string
    {
        $owner = $this->conversationContext->requireOwner();

        try {
            $task = $this->taskRepository->findOneByIdAndOwner($id, $owner);
            if (null === $task) {
                throw new \InvalidArgumentException(\sprintf('Scheduled task #%d not found.', $id));
            }

            $this->entityManager->remove($task);
            $this->entityManager->flush();

            return ToolOutput::encode(['deleted' => true, 'id' => $id]);
        } catch (\InvalidArgumentException $e) {
            return ToolOutput::encode(['deleted' => false, 'error' => $e->getMessage()]);
        }
    }
}
