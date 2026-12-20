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
use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\ScheduledTaskRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\Trigger\TriggerConfigurator;
use App\Tool\Schedule\ScheduleCreateTool;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleCreateToolTest extends TestCase
{
    private ConversationContext $context;
    private ScheduleCreateTool $tool;
    private EntityManagerInterface $em;
    private ScheduledTaskRepository $taskRepository;

    protected function setUp(): void
    {
        $owner = new User();
        $conversation = new Conversation();
        $conversation->setOwner($owner);

        $this->context = new ConversationContext();
        $this->context->set($conversation);

        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->taskRepository = $this->createStub(ScheduledTaskRepository::class);

        $this->tool = new ScheduleCreateTool(
            $this->context,
            new ScheduleComputer(),
            $this->em,
            $this->taskRepository,
            new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)),
        );
    }

    // -------------------------------------------------------------------------
    // Success cases
    // -------------------------------------------------------------------------

    public function testCreateWithCronReturnsValidJson(): void
    {
        $result = ($this->tool)('Morning weather', 'Get the weather report', cron: '0 8 * * *');

        $this->assertJson($result);
    }

    public function testCreateWithCronReturnsCreatedTrue(): void
    {
        $result = ($this->tool)('Daily report', 'Summarize the news', cron: '0 9 * * 1-5');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['created']);
        $this->assertTrue($data['recurring']);
    }

    public function testCreateWithRunAtReturnsOneOffTask(): void
    {
        $future = (new \DateTimeImmutable('+1 day'))->format(\DateTimeInterface::ATOM);

        $result = ($this->tool)('One-off task', 'Do something once', run_at: $future);

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['created']);
        $this->assertFalse($data['recurring']);
    }

    public function testOmittedTimezoneDefaultsToTheOwnerTimezone(): void
    {
        $this->context->requireOwner()->setTimezone('Asia/Tokyo');

        $result = ($this->tool)('Tokyo morning', 'Check the news', cron: '30 6 * * *');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['created']);
        $this->assertSame('06:30', (new \DateTimeImmutable((string) $data['next_run_at']))->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('H:i'));
    }

    public function testCreateWithTimezone(): void
    {
        $result = ($this->tool)('Paris morning', 'Check the news', cron: '0 8 * * *', timezone: 'Europe/Paris');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertTrue($data['created']);
    }

    /**
     * Regression test: the tool used to default a missing timezone to the literal 'UTC',
     * which could differ from the server's — the exact setup of the "briefing quotidien"
     * production incident where the task then fired every minute. Omitting the parameter
     * must now default to the application (server) timezone.
     */
    public function testOmittedTimezoneDefaultsToServerTimezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $result = ($this->tool)('Morning briefing', 'Send the briefing', cron: '30 6 * * *');

            /** @var array<string, mixed> $data */
            $data = json_decode($result, true);

            $this->assertTrue($data['created']);
            $nextRunAt = new \DateTimeImmutable((string) $data['next_run_at']);
            $this->assertSame('06:30', $nextRunAt->format('H:i'));
            $this->assertSame(
                $nextRunAt->setTimezone(new \DateTimeZone('Europe/Paris'))->format('P'),
                $nextRunAt->format('P'),
            );
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testCreatePersistsTask(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist');
        $em->expects($this->once())->method('flush');

        $tool = new ScheduleCreateTool(
            $this->context,
            new ScheduleComputer(),
            $em,
            $this->taskRepository,
            new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)),
        );
        ($tool)('Test', 'Do something', cron: '0 8 * * *');
    }

    public function testResultContainsNextRunAt(): void
    {
        $result = ($this->tool)('Task', 'Prompt', cron: '0 8 * * *');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertArrayHasKey('next_run_at', $data);
        $this->assertNotNull($data['next_run_at']);
    }

    // -------------------------------------------------------------------------
    // Idempotence guard
    // -------------------------------------------------------------------------

    public function testDuplicateTaskReturnsDuplicateFlag(): void
    {
        $existingTask = $this->createStub(ScheduledTask::class);
        $existingTask->method('getId')->willReturn(42);
        $existingTask->method('getTitle')->willReturn('Morning joke');
        $existingTask->method('getNextRunAt')->willReturn(new \DateTimeImmutable('2099-01-01T10:00:00+00:00'));
        $existingTask->method('isRecurring')->willReturn(false);

        $repository = $this->createStub(ScheduledTaskRepository::class);
        $repository->method('findActiveDuplicate')->willReturn($existingTask);

        $tool = new ScheduleCreateTool(
            $this->context,
            new ScheduleComputer(),
            $this->createStub(EntityManagerInterface::class),
            $repository,
            new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)),
        );

        $result = ($tool)('Morning joke', 'Tell a joke', run_at: '2099-01-01T10:00:00+00:00');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertTrue($data['duplicate']);
        $this->assertSame(42, $data['id']);
    }

    // -------------------------------------------------------------------------
    // Validation errors
    // -------------------------------------------------------------------------

    public function testNeitherCronNorRunAtReturnsError(): void
    {
        $result = ($this->tool)('Task', 'Prompt');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('Provide exactly one of', (string) $data['error']);
    }

    public function testBothCronAndRunAtReturnsError(): void
    {
        $result = ($this->tool)('Task', 'Prompt', cron: '0 8 * * *', run_at: (new \DateTimeImmutable('+1 hour'))->format(\DateTimeInterface::ATOM));

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('not both', (string) $data['error']);
    }

    public function testInvalidTimezoneReturnsError(): void
    {
        $result = ($this->tool)('Task', 'Prompt', cron: '0 8 * * *', timezone: 'Not/Valid');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('Invalid timezone', (string) $data['error']);
    }

    public function testPastRunAtReturnsError(): void
    {
        $result = ($this->tool)('Task', 'Prompt', run_at: '2000-01-01T00:00:00+00:00');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('future', (string) $data['error']);
    }

    public function testInvalidDatetimeReturnsError(): void
    {
        $result = ($this->tool)('Task', 'Prompt', run_at: 'not-a-date');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        $this->assertFalse($data['created']);
        $this->assertArrayHasKey('error', $data);
    }

    // -------------------------------------------------------------------------
    // Missing owner
    // -------------------------------------------------------------------------

    public function testNoOwnerThrows(): void
    {
        $context = new ConversationContext();
        $tool = new ScheduleCreateTool(
            $context,
            new ScheduleComputer(),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ScheduledTaskRepository::class),
            new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No authenticated user in the current conversation context');

        ($tool)('Task', 'Prompt', cron: '0 8 * * *');
    }

    private function triggerTool(?ScheduledTask &$persisted = null): ScheduleCreateTool
    {
        $owner = $this->context->requireOwner();
        $feed = (new Feed())->setOwner($owner)->setLabel('Symfony Blog');
        (new \ReflectionProperty(Feed::class, 'id'))->setValue($feed, 12);
        $feeds = $this->createStub(FeedRepository::class);
        $feeds->method('findByOwner')->willReturn([$feed]);
        $feeds->method('find')->willReturn($feed);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted = $entity;
        });

        return new ScheduleCreateTool($this->context, new ScheduleComputer(), $em, $this->taskRepository, new TriggerConfigurator($feeds, $this->createStub(CalendarRepository::class)));
    }

    public function testAFeedTriggerIsCreatedFromTheFeedsLabel(): void
    {
        $persisted = null;
        $result = json_decode(($this->triggerTool($persisted))('Watch', 'Summarise each new article', trigger: 'feed', source: 'symfony blog', keywords: 'release, security'), true);

        self::assertTrue($result['created']);
        self::assertSame('feed', $result['trigger']);
        self::assertInstanceOf(ScheduledTask::class, $persisted);
        self::assertSame(TaskTrigger::FEED, $persisted->getTriggerType());
        self::assertSame(['feed_id' => 12, 'keywords' => ['release', 'security']], $persisted->getTriggerConfig());
        self::assertNull($persisted->getNextRunAt());
    }

    public function testACalendarTriggerWatchesEveryCalendarWhenNoneIsNamed(): void
    {
        $persisted = null;
        $result = json_decode(($this->triggerTool($persisted))('Brief', 'Prepare me for the meeting', trigger: 'calendar', minutes_before: 30), true);

        self::assertTrue($result['created']);
        self::assertSame(['minutes_before' => 30], $persisted?->getTriggerConfig());
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('refusedTriggers')]
    public function testATriggerTheToolCannotSetIsExplained(array $arguments, string $error): void
    {
        $result = json_decode(($this->triggerTool())('Watch', 'Do it', ...$arguments), true);

        self::assertFalse($result['created']);
        self::assertStringContainsString($error, $result['error']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedTriggers(): iterable
    {
        yield 'a webhook belongs to the user' => [['trigger' => 'webhook'], 'created by the user'];
        yield 'an unknown trigger' => [['trigger' => 'email'], 'schedule, feed or calendar'];
        yield 'a clock on a feed trigger' => [['trigger' => 'feed', 'cron' => '0 8 * * *'], 'takes no "cron"'];
        yield 'an unknown feed' => [['trigger' => 'feed', 'source' => 'Nope'], 'Available: Symfony Blog'];
        yield 'a lead time over a day' => [['trigger' => 'calendar', 'minutes_before' => 5000], 'minutes_before'];
    }

    public function testTheSameTriggeredTaskIsNotCreatedTwice(): void
    {
        $existing = (new ScheduledTask())->setTitle('Watch')->setPrompt('Do it')->setTriggerType(TaskTrigger::FEED);
        $repository = $this->createStub(ScheduledTaskRepository::class);
        $repository->method('findByOwner')->willReturn([$existing]);
        $tool = new ScheduleCreateTool($this->context, new ScheduleComputer(), $this->em, $repository, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));

        $result = json_decode($tool('Watch', 'Do it', trigger: 'feed'), true);

        self::assertFalse($result['created']);
        self::assertTrue($result['duplicate']);
    }

    public function testACronFasterThanOncePerHourIsRefusedWithAReadableError(): void
    {
        $data = json_decode(($this->tool)('Spam', 'Do it', cron: '*/5 * * * *'), true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('more than once an hour', $data['error']);
    }

    public function testEndsAtStopsARecurringTaskAtTheEndOfThatDay(): void
    {
        $persisted = null;
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('persist')->willReturnCallback(static function (object $task) use (&$persisted): void {
            $persisted = $task;
        });
        $tool = new ScheduleCreateTool($this->context, new ScheduleComputer(), $this->em, $this->taskRepository, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));
        $end = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');

        $data = json_decode($tool('Daily', 'Do it', cron: '0 9 * * *', timezone: 'Europe/Paris', ends_at: $end), true);

        $this->assertTrue($data['created']);
        $this->assertSame($end.' 23:59:59', $persisted->getEndsAt()?->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i:s'));
    }

    public function testEndsAtIsRefusedOnAOneOffTaskAndInThePast(): void
    {
        $oneOff = json_decode(($this->tool)('Once', 'Do it', run_at: '+2 days', ends_at: '2099-01-01'), true);
        $past = json_decode(($this->tool)('Daily', 'Do it', cron: '0 9 * * *', ends_at: '2001-01-01'), true);

        $this->assertFalse($oneOff['created']);
        $this->assertFalse($past['created']);
    }

    public function testNotifyAndRememberAreSetOnTheTask(): void
    {
        $persisted = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $task) use (&$persisted): void {
            $persisted = $task;
        });
        $tool = new ScheduleCreateTool($this->context, new ScheduleComputer(), $em, $this->taskRepository, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));

        $data = json_decode($tool('Price watch', 'Check the price', cron: '0 9 * * *', notify: 'when_relevant', remember: true), true);

        $this->assertTrue($data['created']);
        $this->assertSame(TaskNotifyMode::WHEN_RELEVANT, $persisted->getNotifyMode());
        $this->assertTrue($persisted->isRemember());
    }

    public function testAnUnknownNotifyModeIsRefusedWithAReadableError(): void
    {
        $data = json_decode(($this->tool)('Price watch', 'Check', cron: '0 9 * * *', notify: 'sometimes'), true);

        $this->assertFalse($data['created']);
        $this->assertStringContainsString('when_relevant', $data['error']);
    }
}
