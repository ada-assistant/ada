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
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Tool\Schedule\ScheduleEditTool;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleEditToolTest extends TestCase
{
    private User $owner;
    private ConversationContext $context;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->owner = new User();
        $conversation = new Conversation();
        $conversation->setOwner($this->owner);

        $this->context = new ConversationContext();
        $this->context->set($conversation);

        $this->em = $this->createStub(EntityManagerInterface::class);
    }

    private function makeTask(int $id = 1, string $cron = '0 8 * * *'): ScheduledTask
    {
        $task = (new ScheduledTask())
            ->setOwner($this->owner)
            ->setTitle('Original title')
            ->setPrompt('Original prompt')
            ->setCronExpression($cron)
            ->setTimezone('UTC')
            ->setActive(true);

        (new \ReflectionProperty(ScheduledTask::class, 'id'))->setValue($task, $id);

        return $task;
    }

    private function buildTool(?ScheduledTask $task = null): ScheduleEditTool
    {
        $repo = $this->createStub(ScheduledTaskRepository::class);
        $repo->method('findOneByIdAndOwner')->willReturn($task);

        return new ScheduleEditTool($this->context, $repo, new ScheduleComputer(), $this->em, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));
    }

    // -------------------------------------------------------------------------
    // Success cases
    // -------------------------------------------------------------------------

    public function testEditTitleReturnsValidJson(): void
    {
        $tool = $this->buildTool($this->makeTask());

        $result = ($tool)(1, title: 'New title');

        $this->assertJson($result);
    }

    public function testEditTitleUpdatesTask(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        ($tool)(1, title: 'New title');

        $this->assertSame('New title', $task->getTitle());
    }

    public function testEditPromptUpdatesTask(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        ($tool)(1, prompt: 'New prompt');

        $this->assertSame('New prompt', $task->getPrompt());
    }

    public function testEditCronUpdatesSchedule(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        ($tool)(1, cron: '0 9 * * *');

        $this->assertSame('0 9 * * *', $task->getCronExpression());
        $this->assertNull($task->getRunAt());
        $this->assertNotNull($task->getNextRunAt());
    }

    public function testEditRunAtConvertsToOneOff(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        $future = (new \DateTimeImmutable('+2 hours'))->format(\DateTimeInterface::ATOM);

        ($tool)(1, run_at: $future);

        $this->assertNull($task->getCronExpression());
        $this->assertNotNull($task->getRunAt());
    }

    public function testEditTimezoneRecalculatesNextRunAt(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        ($tool)(1, timezone: 'America/New_York');

        $this->assertSame('America/New_York', $task->getTimezone());
        // nextRunAt should be recalculated (or at least not null)
        $this->assertNotNull($task->getNextRunAt());
    }

    public function testEditActiveToFalse(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        ($tool)(1, active: false);

        $this->assertFalse($task->isActive());
    }

    public function testEditReturnsUpdatedTrueAndId(): void
    {
        $task = $this->makeTask(42);
        $tool = $this->buildTool($task);

        $result = ($tool)(42, title: 'Updated');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['updated']);
        $this->assertSame(42, $data['id']);
    }

    public function testEditFlushes(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');

        $repo = $this->createStub(ScheduledTaskRepository::class);
        $repo->method('findOneByIdAndOwner')->willReturn($this->makeTask());
        $tool = new ScheduleEditTool($this->context, $repo, new ScheduleComputer(), $em, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));

        ($tool)(1, title: 'Anything');
    }

    // -------------------------------------------------------------------------
    // Validation errors
    // -------------------------------------------------------------------------

    public function testEditBothCronAndRunAtReturnsError(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        $result = ($tool)(1, cron: '0 8 * * *', run_at: (new \DateTimeImmutable('+1 hour'))->format(\DateTimeInterface::ATOM));

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['updated']);
        $this->assertStringContainsString('not both', (string) $data['error']);
    }

    public function testARefusedEditLeavesNothingBehindForTheNextFlush(): void
    {
        $task = $this->makeTask();
        $conversation = new Conversation();
        $conversation->setTitle('Original title');
        $task->setConversation($conversation);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->expects($this->once())->method('refresh')->with($task);
        $this->em->expects($this->never())->method('flush');

        $data = json_decode(($this->buildTool($task))(1, title: 'New title', timezone: 'Mars/Olympus'), true);

        $this->assertFalse($data['updated']);
        $this->assertSame('Original title', $conversation->getTitle());
    }

    public function testEditInvalidTimezoneReturnsError(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        $result = ($tool)(1, timezone: 'Bad/Zone');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['updated']);
        $this->assertStringContainsString('Invalid timezone', (string) $data['error']);
    }

    public function testEditPastRunAtReturnsError(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);

        $result = ($tool)(1, run_at: '2000-01-01T00:00:00+00:00');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['updated']);
        $this->assertStringContainsString('future', (string) $data['error']);
    }

    // -------------------------------------------------------------------------
    // Security
    // -------------------------------------------------------------------------

    public function testEditNotFoundReturnsError(): void
    {
        $tool = $this->buildTool(null);

        $result = ($tool)(99, title: 'Hacked');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['updated']);
        $this->assertStringContainsString('not found', (string) $data['error']);
    }

    public function testEditAnotherUsersTaskReturnsError(): void
    {
        // findOneByIdAndOwner returns null when the task belongs to another user.
        $tool = $this->buildTool(null);

        $result = ($tool)(1, title: 'Hacked');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['updated']);
        $this->assertArrayHasKey('error', $data);
    }

    public function testNoOwnerThrows(): void
    {
        $tool = new ScheduleEditTool(
            new ConversationContext(),
            $this->createStub(ScheduledTaskRepository::class),
            new ScheduleComputer(),
            $this->createStub(EntityManagerInterface::class),
            new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No authenticated user in the current conversation context');

        ($tool)(1, title: 'Test');
    }

    public function testATaskMovesFromTheClockToACalendarTrigger(): void
    {
        $task = $this->makeTask()->setNextRunAt(new \DateTimeImmutable('+1 day'));

        $result = json_decode(($this->buildTool($task))(1, trigger: 'calendar', minutes_before: 10, keywords: 'client'), true);

        self::assertTrue($result['updated']);
        self::assertSame('calendar', $result['trigger']);
        self::assertNull($result['next_run_at']);
        self::assertSame(['minutes_before' => 10, 'keywords' => ['client']], $task->getTriggerConfig());
        self::assertNull($task->getCronExpression());
    }

    public function testOneSettingOfATriggerChangesWithoutTheOthers(): void
    {
        $task = $this->makeTask()->setCronExpression(null)->setTriggerType(TaskTrigger::CALENDAR)->setTriggerConfig(['minutes_before' => 10, 'keywords' => ['client']])->setActive(false);

        ($this->buildTool($task))(1, minutes_before: 45);

        self::assertSame(['minutes_before' => 45, 'keywords' => ['client']], $task->getTriggerConfig());
        self::assertFalse($task->isActive());

        ($this->buildTool($task))(1, keywords: '');

        self::assertSame(['minutes_before' => 45], $task->getTriggerConfig());
    }

    public function testACronPutsATriggeredTaskBackOnTheClock(): void
    {
        $task = $this->makeTask()->setCronExpression(null)->setTriggerType(TaskTrigger::FEED)->setTriggerConfig(['keywords' => ['php']]);

        $result = json_decode(($this->buildTool($task))(1, cron: '0 9 * * *'), true);

        self::assertSame('schedule', $result['trigger']);
        self::assertNotNull($result['next_run_at']);
        self::assertSame([], $task->getTriggerConfig());
    }

    public function testResumingAPolledTaskForgetsWhatItHadSeen(): void
    {
        $task = $this->makeTask()->setCronExpression(null)->setTriggerType(TaskTrigger::FEED)->setTriggerCursor(['feeds' => ['f1' => ['a']]])->setActive(false);

        ($this->buildTool($task))(1, active: true);

        self::assertNull($task->getTriggerCursor());
        self::assertTrue($task->isActive());
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('refusedTriggerEdits')]
    public function testATriggerEditTheToolCannotMakeIsExplained(array $arguments, string $error): void
    {
        $result = json_decode(($this->buildTool($this->makeTask()))(1, ...$arguments), true);

        self::assertFalse($result['updated']);
        self::assertStringContainsString($error, $result['error']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedTriggerEdits(): iterable
    {
        yield 'a webhook belongs to the user' => [['trigger' => 'webhook'], 'set by the user'];
        yield 'a clock on a feed trigger' => [['trigger' => 'feed', 'cron' => '0 8 * * *'], 'takes no "cron"'];
        yield 'an unknown trigger' => [['trigger' => 'email'], 'schedule, feed or calendar'];
    }

    public function testEndsAtIsSetAndCleared(): void
    {
        $task = $this->makeTask();
        $tool = $this->buildTool($task);
        $end = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');

        ($tool)(1, ends_at: $end);
        $this->assertSame($end, $task->getEndsAt()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));

        ($tool)(1, ends_at: '');
        $this->assertNull($task->getEndsAt());
    }

    public function testACronFasterThanOncePerHourIsRefused(): void
    {
        $task = $this->makeTask();

        $data = json_decode(($this->buildTool($task))(1, cron: '* * * * *'), true);

        $this->assertFalse($data['updated']);
        $this->assertSame('0 8 * * *', $task->getCronExpression());
    }

    public function testNotifyAndRememberAreEditable(): void
    {
        $task = $this->makeTask();

        $data = json_decode(($this->buildTool($task))(1, notify: 'when_relevant', remember: true), true);

        $this->assertTrue($data['updated']);
        $this->assertSame(TaskNotifyMode::WHEN_RELEVANT, $task->getNotifyMode());
        $this->assertTrue($task->isRemember());
    }
}
