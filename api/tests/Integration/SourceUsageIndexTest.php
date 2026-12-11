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

namespace App\Tests\Integration;

use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Integration\SourceUsageIndex;
use App\Repository\ChatMessageRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SourceUsageIndexTest extends TestCase
{
    public function testTasksUsingASourceAreDedupedAndSortedByTitle(): void
    {
        $index = $this->index([
            $this->row(2, 'zeta', [['type' => 'calendar', 'id' => 4]]),
            $this->row(1, 'Alpha', [['type' => 'calendar', 'id' => 4], ['type' => 'feed', 'id' => 4]]),
            $this->row(1, 'Alpha', [['type' => 'calendar', 'id' => 4]]),
            $this->row(3, 'Unrelated', [['type' => 'calendar', 'id' => 5]]),
            $this->row(4, 'Wrong type', [['type' => 'feed', 'id' => 4]]),
        ]);

        self::assertSame([['id' => 1, 'title' => 'Alpha'], ['id' => 2, 'title' => 'zeta']], $index->tasksUsing(new User(), 'calendar', 4));
    }

    public function testMalformedSourcesAreIgnored(): void
    {
        $index = $this->index([
            ['task_id' => 1, 'title' => 'T', 'steps' => [['tool' => 'x', 'sources' => [['type' => 'calendar', 'id' => '4'], 'junk', ['type' => 3, 'id' => 4]]], ['tool' => 'y']]],
            ['task_id' => 2, 'title' => 'N', 'steps' => null],
        ]);

        self::assertSame([], $index->tasksUsing(new User(), 'calendar', 4));
    }

    public function testSourcesReadByATaskAreDistinct(): void
    {
        $index = $this->index([
            $this->row(1, 'T', [['type' => 'calendar', 'id' => 4], ['type' => 'feed', 'id' => 2]]),
            $this->row(1, 'T', [['type' => 'calendar', 'id' => 4]]),
        ]);
        $task = (new ScheduledTask())->setOwner(new User());

        self::assertSame([['type' => 'calendar', 'id' => 4], ['type' => 'feed', 'id' => 2]], $index->sourcesReadBy($task));
    }

    public function testATaskWithoutOwnerReadsNothing(): void
    {
        self::assertSame([], $this->index([])->sourcesReadBy(new ScheduledTask()));
    }

    public function testTheWindowIsThirtyDays(): void
    {
        $repository = $this->createMock(ChatMessageRepository::class);
        $repository->expects(self::once())->method('findScheduledTaskSteps')
            ->with(self::anything(), self::callback(static fn (\DateTimeImmutable $since): bool => '2026-09-05' === $since->format('Y-m-d')))
            ->willReturn([]);

        (new SourceUsageIndex($repository, new MockClock('2026-10-05 12:00:00')))->tasksUsing(new User(), 'feed', 1);
    }

    /**
     * @param list<array{task_id: int, title: string, steps: list<array<string, mixed>>|null}> $rows
     */
    private function index(array $rows): SourceUsageIndex
    {
        $repository = $this->createStub(ChatMessageRepository::class);
        $repository->method('findScheduledTaskSteps')->willReturn($rows);

        return new SourceUsageIndex($repository, new MockClock('2026-10-05 12:00:00'));
    }

    /**
     * @param list<array{type: string, id: int}> $sources
     *
     * @return array{task_id: int, title: string, steps: list<array<string, mixed>>}
     */
    private function row(int $taskId, string $title, array $sources): array
    {
        return ['task_id' => $taskId, 'title' => $title, 'steps' => [['tool' => 'x', 'sources' => $sources]]];
    }
}
