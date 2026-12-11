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

namespace App\Tests\Tool\Schedule;

use App\Ai\ConversationContext;
use App\Entity\Conversation;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Tool\Schedule\ScheduleListTool;
use PHPUnit\Framework\TestCase;

final class ScheduleListToolTest extends TestCase
{
    private User $owner;
    private ConversationContext $context;

    protected function setUp(): void
    {
        $this->owner = new User();
        $conversation = new Conversation();
        $conversation->setOwner($this->owner);

        $this->context = new ConversationContext();
        $this->context->set($conversation);
    }

    /** @param list<ScheduledTask> $tasks */
    private function buildTool(array $tasks = []): ScheduleListTool
    {
        $repo = $this->createStub(ScheduledTaskRepository::class);
        $repo->method('findByOwner')->willReturn($tasks);

        return new ScheduleListTool($this->context, $repo, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));
    }

    public function testListReturnsValidJson(): void
    {
        $result = ($this->buildTool())();

        $this->assertJson($result);
    }

    public function testListEmptyReturnsEmptyTasksArray(): void
    {
        $result = ($this->buildTool())();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertSame([], $data['tasks']);
    }

    public function testListReturnsAllOwnerTasks(): void
    {
        $task1 = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task 1')->setPrompt('p1')->setCronExpression('0 8 * * *');
        $task2 = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task 2')->setPrompt('p2')->setRunAt(new \DateTimeImmutable('+1 day'));
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task1, 1);
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task2, 2);

        $result = ($this->buildTool([$task1, $task2]))();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertCount(2, $data['tasks']);
    }

    public function testListTaskContainsExpectedKeys(): void
    {
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Task')->setPrompt('Prompt')->setCronExpression('0 9 * * *');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 7);

        $result = ($this->buildTool([$task]))();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        /** @var array<string, mixed> $first */
        $first = $data['tasks'][0];

        $this->assertArrayHasKey('id', $first);
        $this->assertArrayHasKey('title', $first);
        $this->assertArrayHasKey('prompt', $first);
        $this->assertArrayHasKey('recurring', $first);
        $this->assertArrayHasKey('cron', $first);
        $this->assertArrayHasKey('run_at', $first);
        $this->assertArrayHasKey('timezone', $first);
        $this->assertArrayHasKey('active', $first);
        $this->assertArrayHasKey('next_run_at', $first);
        $this->assertArrayHasKey('last_run_at', $first);
    }

    public function testListRecurringTaskHasCronSet(): void
    {
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Recurring')->setPrompt('p')->setCronExpression('0 8 * * *');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 1);

        $result = ($this->buildTool([$task]))();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        /** @var array<string, mixed> $first */
        $first = $data['tasks'][0];

        $this->assertTrue($first['recurring']);
        $this->assertSame('0 8 * * *', $first['cron']);
        $this->assertNull($first['run_at']);
    }

    public function testListOneOffTaskHasRunAtSet(): void
    {
        $runAt = new \DateTimeImmutable('+1 day');
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('One-off')->setPrompt('p')->setRunAt($runAt);
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 2);

        $result = ($this->buildTool([$task]))();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        /** @var array<string, mixed> $first */
        $first = $data['tasks'][0];

        $this->assertFalse($first['recurring']);
        $this->assertNull($first['cron']);
        $this->assertNotNull($first['run_at']);
    }

    public function testListFilteredByOwner(): void
    {
        // The mock returns only 1 task for this owner — other users' tasks are excluded by the repository.
        $task = (new ScheduledTask())->setOwner($this->owner)->setTitle('Mine')->setPrompt('p')->setCronExpression('0 8 * * *');
        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, 1);

        $result = ($this->buildTool([$task]))();

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertCount(1, $data['tasks']);
    }

    public function testNoOwnerThrows(): void
    {
        $tool = new ScheduleListTool(new ConversationContext(), $this->createStub(ScheduledTaskRepository::class), new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No authenticated user in the current conversation context');

        ($tool)();
    }
}
