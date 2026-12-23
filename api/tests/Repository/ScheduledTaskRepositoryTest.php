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

namespace App\Tests\Repository;

use App\Entity\ScheduledTask;
use App\Enum\TaskTrigger;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use App\Repository\ScheduledTaskRepository;
use App\Repository\ScheduledTaskRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduledTaskRepositoryTest extends KernelTestCase
{
    private ScheduledTaskRepository $repository;

    protected function setUp(): void
    {
        $this->repository = self::getContainer()->get(ScheduledTaskRepository::class);
    }

    private function reload(ScheduledTask $task): ScheduledTask
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(ScheduledTask::class, $task->getId());
    }

    public function testTheClockOnlyFindsClockTasksAndThePollerOnlyActivePolledOnes(): void
    {
        $due = ScheduledTaskFactory::createOne(['nextRunAt' => new \DateTimeImmutable('-1 minute')]);
        $feed = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create();
        $calendar = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::CALENDAR)->create();
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::CALENDAR)->create(['active' => false]);
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create();
        // a stray nextRunAt on a triggered task must not put it on the clock
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['active' => false, 'nextRunAt' => new \DateTimeImmutable('-1 minute')]);

        self::assertSame([$due->getId()], array_map(static fn (ScheduledTask $task) => $task->getId(), $this->repository->findDue(new \DateTimeImmutable())));
        self::assertSame([$feed->getId(), $calendar->getId()], array_map(static fn (ScheduledTask $task) => $task->getId(), $this->repository->findPollable()));
    }

    public function testABlockedAccountsTasksAreNeitherDueNorPolled(): void
    {
        $blocked = UserFactory::createOne(['isBlocked' => true]);
        ScheduledTaskFactory::createOne(['owner' => $blocked, 'nextRunAt' => new \DateTimeImmutable('-1 minute')]);
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['owner' => $blocked]);

        self::assertSame([], $this->repository->findDue(new \DateTimeImmutable()));
        self::assertSame([], $this->repository->findPollable());
    }

    public function testAnOwnersTasksListTheActiveOnesFirstThenTheOnesWithNoNextRunThenByNextRun(): void
    {
        $owner = UserFactory::createOne();
        $later = ScheduledTaskFactory::createOne(['owner' => $owner, 'nextRunAt' => new \DateTimeImmutable('+2 days')]);
        $paused = ScheduledTaskFactory::createOne(['owner' => $owner, 'active' => false, 'nextRunAt' => new \DateTimeImmutable('+1 hour')]);
        $sooner = ScheduledTaskFactory::createOne(['owner' => $owner, 'nextRunAt' => new \DateTimeImmutable('+1 day')]);
        $triggered = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['owner' => $owner, 'nextRunAt' => null]);
        ScheduledTaskFactory::createOne();

        self::assertSame(
            [$triggered->getId(), $sooner->getId(), $later->getId(), $paused->getId()],
            array_map(static fn (ScheduledTask $task) => $task->getId(), $this->repository->findByOwner($owner)),
        );
    }

    public function testAWebhookTaskIsFoundByItsTokenHashOnlyWhileItIsOne(): void
    {
        $hooked = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['webhookTokenHash' => 'abc']);
        ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['webhookTokenHash' => 'def']);

        self::assertSame($hooked->getId(), $this->repository->findOneByWebhookTokenHash('abc')?->getId());
        self::assertNull($this->repository->findOneByWebhookTokenHash('def'));
        self::assertNull($this->repository->findOneByWebhookTokenHash('nope'));
    }

    public function testTheTargetedUpdatesWriteOneColumnAndLeaveTheTimestampAlone(): void
    {
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create();
        $updatedAt = $this->reload($task)->getUpdatedAt();
        $at = new \DateTimeImmutable('2026-12-10T09:00:00');

        $this->repository->persistTriggerCursor($task, ['feeds' => ['f1' => ['a', 'b']]]);
        $this->repository->persistLastRun($task, $at);
        $this->repository->persistSuspension($task);

        $stored = $this->reload($task);
        self::assertSame(['feeds' => ['f1' => ['a', 'b']]], $stored->getTriggerCursor());
        self::assertEquals($at, $stored->getLastRunAt());
        self::assertFalse($stored->isActive());
        self::assertEquals($updatedAt, $stored->getUpdatedAt());

        $this->repository->persistTriggerCursor($task, null);
        self::assertNull($this->reload($task)->getTriggerCursor());
    }

    public function testOnlyTheRunsATriggerStartedInTheWindowAreCounted(): void
    {
        $runs = self::getContainer()->get(ScheduledTaskRunRepository::class);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create();
        ScheduledTaskRunFactory::new()->success()->many(2)->create(['task' => $task, 'triggerType' => TaskTrigger::WEBHOOK]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task, 'triggerType' => TaskTrigger::FEED]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task, 'triggerType' => TaskTrigger::WEBHOOK, 'startedAt' => new \DateTimeImmutable('-2 days')]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task, 'triggerType' => TaskTrigger::SCHEDULE]);
        ScheduledTaskRunFactory::new()->success()->create(['triggerType' => TaskTrigger::WEBHOOK]);

        self::assertSame(3, $runs->countTriggeredSince($task, new \DateTimeImmutable('-24 hours')));
    }
}
