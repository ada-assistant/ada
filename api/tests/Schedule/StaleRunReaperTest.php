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

namespace App\Tests\Schedule;

use App\Enum\ScheduledTaskRunStatus;
use App\Factory\ConversationFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use App\Mercure\UserEventPublisher;
use App\Repository\ScheduledTaskRunRepository;
use App\Schedule\StaleRunReaper;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class StaleRunReaperTest extends KernelTestCase
{
    public function testEveryRunItFailsIsAnnouncedToItsOwner(): void
    {
        $owner = UserFactory::createOne();
        $task = ScheduledTaskFactory::createOne(['owner' => $owner]);
        $conversation = ConversationFactory::createOne(['owner' => $owner]);
        $stale = ScheduledTaskRunFactory::new()->running()->create(['task' => $task, 'conversation' => $conversation, 'startedAt' => new \DateTimeImmutable('-2 hours')]);
        $fresh = ScheduledTaskRunFactory::new()->running()->create(['task' => $task, 'startedAt' => new \DateTimeImmutable('-1 minute')]);

        $announced = [];
        $events = $this->createStub(UserEventPublisher::class);
        $events->method('taskRun')->willReturnCallback(static function ($user, int $taskId, int $runId, string $status, ?int $conversationId) use (&$announced): void {
            $announced[] = [$user->getId(), $taskId, $runId, $status, $conversationId];
        });

        $reaper = new StaleRunReaper(self::getContainer()->get(ScheduledTaskRunRepository::class), new \Psr\Log\NullLogger(), $events, self::getContainer()->get(\App\Repository\UserRepository::class));
        $count = $reaper->reap(new \DateTimeImmutable());

        self::assertSame(1, $count);
        self::assertSame([[$owner->getId(), $task->getId(), $stale->getId(), ScheduledTaskRunStatus::FAILURE->value, $conversation->getId()]], $announced);
        self::assertSame(ScheduledTaskRunStatus::RUNNING, self::getContainer()->get(ScheduledTaskRunRepository::class)->find($fresh->getId())?->getStatus());
    }
}
