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

use App\Entity\ScheduledTaskRun;
use App\Enum\ScheduledTaskRunStatus;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use App\Repository\ScheduledTaskRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduledTaskRunRepositoryTest extends KernelTestCase
{
    private ScheduledTaskRunRepository $repository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->repository = self::getContainer()->get(ScheduledTaskRunRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testStatsCountFinishedRunsAndTheirSuccesses(): void
    {
        $task = ScheduledTaskFactory::createOne();
        ScheduledTaskRunFactory::new()->success()->many(2)->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->success()->create();

        self::assertSame(['run_count' => 3, 'success_count' => 2], $this->repository->statsFor($task));
    }

    public function testStatsOfATaskWithoutRunsAreZero(): void
    {
        self::assertSame(['run_count' => 0, 'success_count' => 0], $this->repository->statsFor(ScheduledTaskFactory::createOne()));
    }

    public function testFindRecentByTaskReturnsRunsOrderedByStartedAtDesc(): void
    {
        $task = ScheduledTaskFactory::createOne();

        $run1 = ScheduledTaskRunFactory::createOne([
            'task' => $task,
            'startedAt' => new \DateTimeImmutable('-2 hours'),
            'finishedAt' => new \DateTimeImmutable('-1 hour 55 minutes'),
        ]);
        $run2 = ScheduledTaskRunFactory::createOne([
            'task' => $task,
            'startedAt' => new \DateTimeImmutable('-1 hour'),
            'finishedAt' => new \DateTimeImmutable('-55 minutes'),
        ]);
        // Different task — must not appear.
        ScheduledTaskRunFactory::createOne();

        $results = $this->repository->findRecentByTask($task, 5);

        self::assertCount(2, $results);
        self::assertSame($run2->getId(), $results[0]->getId(), 'Most recent first');
        self::assertSame($run1->getId(), $results[1]->getId());
    }

    public function testFindRecentByTaskRespectsLimit(): void
    {
        $task = ScheduledTaskFactory::createOne();
        ScheduledTaskRunFactory::createMany(4, ['task' => $task]);

        $results = $this->repository->findRecentByTask($task, 2);

        self::assertCount(2, $results);
    }

    public function testFindLatestByTasksReturnsOneRunPerTask(): void
    {
        $task1 = ScheduledTaskFactory::createOne();
        $task2 = ScheduledTaskFactory::createOne();

        // Two runs for task1 — only the most recent should be returned.
        ScheduledTaskRunFactory::createOne([
            'task' => $task1,
            'startedAt' => new \DateTimeImmutable('-2 hours'),
            'finishedAt' => new \DateTimeImmutable('-1 hour 55 minutes'),
        ]);
        $latest1 = ScheduledTaskRunFactory::createOne([
            'task' => $task1,
            'startedAt' => new \DateTimeImmutable('-30 minutes'),
            'finishedAt' => new \DateTimeImmutable('-25 minutes'),
        ]);

        // One run for task2.
        $only2 = ScheduledTaskRunFactory::createOne([
            'task' => $task2,
            'startedAt' => new \DateTimeImmutable('-1 hour'),
            'finishedAt' => new \DateTimeImmutable('-55 minutes'),
        ]);

        $latestRuns = $this->repository->findLatestByTasks([$task1, $task2]);

        self::assertCount(2, $latestRuns);
        self::assertSame($latest1->getId(), $latestRuns[$task1->getId()]->getId());
        self::assertSame($only2->getId(), $latestRuns[$task2->getId()]->getId());
    }

    public function testFindLatestByTasksWithEmptyArrayReturnsEmpty(): void
    {
        self::assertSame([], $this->repository->findLatestByTasks([]));
    }

    public function testFindRecentByOwnerFiltersCorrectly(): void
    {
        $owner = UserFactory::createOne();
        $otherOwner = UserFactory::createOne();

        $task = ScheduledTaskFactory::createOne(['owner' => $owner]);
        $otherTask = ScheduledTaskFactory::createOne(['owner' => $otherOwner]);

        ScheduledTaskRunFactory::createMany(3, ['task' => $task]);
        ScheduledTaskRunFactory::createMany(2, ['task' => $otherTask]);

        $results = $this->repository->findRecentByOwner($owner, 20);

        self::assertCount(3, $results);
        foreach ($results as $run) {
            self::assertInstanceOf(ScheduledTaskRun::class, $run);
            self::assertSame($owner->getId(), $run->getTask()?->getOwner()?->getId());
        }
    }

    public function testFindRecentByOwnerRespectsLimit(): void
    {
        $owner = UserFactory::createOne();
        $task = ScheduledTaskFactory::createOne(['owner' => $owner]);
        ScheduledTaskRunFactory::createMany(10, ['task' => $task]);

        $results = $this->repository->findRecentByOwner($owner, 4);

        self::assertCount(4, $results);
    }

    public function testFailStaleRunningFlipsOnlyStaleRunningRuns(): void
    {
        $task = ScheduledTaskFactory::createOne();
        $now = new \DateTimeImmutable();

        // Stale RUNNING (started well before the threshold) — must be reaped.
        $stale = ScheduledTaskRunFactory::new()->running()->create([
            'task' => $task,
            'startedAt' => new \DateTimeImmutable('-1 hour'),
        ]);
        // Fresh RUNNING (started just now) — still legitimately in flight, must be left alone.
        $fresh = ScheduledTaskRunFactory::new()->running()->create([
            'task' => $task,
            'startedAt' => new \DateTimeImmutable('-1 minute'),
        ]);
        // Already finished — must be left alone.
        $done = ScheduledTaskRunFactory::createOne([
            'task' => $task,
            'status' => ScheduledTaskRunStatus::SUCCESS,
            'startedAt' => new \DateTimeImmutable('-2 hours'),
            'finishedAt' => new \DateTimeImmutable('-1 hour 59 minutes'),
        ]);

        $staleId = $stale->getId();
        $freshId = $fresh->getId();
        $doneId = $done->getId();

        $threshold = $now->sub(new \DateInterval('PT600S'));
        $count = $this->repository->failStaleRunning($threshold, $now, 'reaped by test');

        self::assertSame(1, $count);

        // Bulk UPDATE bypasses the UoW: clear it so the reads below hit the database.
        $this->entityManager->clear();

        $reaped = $this->repository->find($staleId);
        self::assertNotNull($reaped);
        self::assertSame(ScheduledTaskRunStatus::FAILURE, $reaped->getStatus());
        self::assertNotNull($reaped->getFinishedAt());
        self::assertSame('reaped by test', $reaped->getErrorMessage());

        self::assertSame(ScheduledTaskRunStatus::RUNNING, $this->repository->find($freshId)?->getStatus());
        self::assertSame(ScheduledTaskRunStatus::SUCCESS, $this->repository->find($doneId)?->getStatus());
    }

    public function testMarkSuccessAndMarkFailureHelpersUpdateStatus(): void
    {
        $task = ScheduledTaskFactory::createOne();
        $run = ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        self::assertSame(ScheduledTaskRunStatus::RUNNING, $run->getStatus());

        $run->markSuccess(new \DateTimeImmutable());
        self::assertSame(ScheduledTaskRunStatus::SUCCESS, $run->getStatus());
        self::assertNotNull($run->getFinishedAt());

        $run->markFailure(new \DateTimeImmutable(), 'oops');
        self::assertSame(ScheduledTaskRunStatus::FAILURE, $run->getStatus());
        self::assertSame('oops', $run->getErrorMessage());
    }

    public function testAPageIsCutByCursorAndTheExtraRowSaysThereIsMore(): void
    {
        $task = ScheduledTaskFactory::createOne();
        $runs = ScheduledTaskRunFactory::new()->success()->many(5)->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->success()->create();

        $page = $this->repository->findPage($task, 'all', null, 3);
        self::assertSame([$runs[4]->getId(), $runs[3]->getId(), $runs[2]->getId(), $runs[1]->getId()], array_map(static fn (ScheduledTaskRun $r) => $r->getId(), $page));

        $next = $this->repository->findPage($task, 'all', $runs[2]->getId(), 3);
        self::assertSame([$runs[1]->getId(), $runs[0]->getId()], array_map(static fn (ScheduledTaskRun $r) => $r->getId(), $next));
    }

    public function testThePageFiltersByStatus(): void
    {
        $task = ScheduledTaskFactory::createOne();
        ScheduledTaskRunFactory::new()->success()->many(2)->create(['task' => $task]);
        $failed = ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        self::assertSame([$failed->getId()], array_map(static fn (ScheduledTaskRun $r) => $r->getId(), $this->repository->findPage($task, 'failure')));
        self::assertCount(2, $this->repository->findPage($task, 'success'));
        self::assertCount(4, $this->repository->findPage($task, 'all'));
    }

    public function testNeighboursAreNullAtBothEnds(): void
    {
        $task = ScheduledTaskFactory::createOne();
        [$first, $middle, $last] = ScheduledTaskRunFactory::new()->success()->many(3)->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->success()->create();

        self::assertSame(['previous' => null, 'next' => $middle->getId()], $this->repository->neighbours($first));
        self::assertSame(['previous' => $first->getId(), 'next' => $last->getId()], $this->repository->neighbours($middle));
        self::assertSame(['previous' => $middle->getId(), 'next' => null], $this->repository->neighbours($last));
    }

    public function testTheLatestFinishedRunSkipsOneStillRunning(): void
    {
        $task = ScheduledTaskFactory::createOne();
        $done = ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        self::assertSame($done->getId(), $this->repository->findLatestFinished($task)?->getId());
        self::assertNull($this->repository->findLatestFinished(ScheduledTaskFactory::createOne()));
    }

    public function testASilentRunIsAFinishedRunThatSucceeded(): void
    {
        $task = ScheduledTaskFactory::createOne();
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT]);
        ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);

        self::assertSame(['run_count' => 3, 'success_count' => 2], $this->repository->statsFor($task));
    }

    public function testTheSilentStreakCountsTheQuietRunsSinceTheLastDeliveredResult(): void
    {
        $task = ScheduledTaskFactory::createOne();
        ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT, 'startedAt' => new \DateTimeImmutable('-5 days')]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task, 'startedAt' => new \DateTimeImmutable('-4 days')]);
        $first = ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT, 'startedAt' => new \DateTimeImmutable('-3 days')]);
        ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT, 'startedAt' => new \DateTimeImmutable('-2 days')]);

        $streak = $this->repository->silentStreak($task);

        self::assertSame(2, $streak['count']);
        self::assertSame($first->getStartedAt()->format('Y-m-d H:i'), $streak['since']?->format('Y-m-d H:i'));
        self::assertSame(['count' => 0, 'since' => null], $this->repository->silentStreak(ScheduledTaskFactory::createOne()));
    }

    public function testTheLastSuccessfulRunSkipsSilentAndFailedOnes(): void
    {
        $task = ScheduledTaskFactory::createOne();
        $delivered = ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT]);
        ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);

        self::assertSame($delivered->getId(), $this->repository->findLastSuccessful($task)?->getId());
    }
}
