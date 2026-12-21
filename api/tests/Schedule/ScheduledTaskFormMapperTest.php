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

use App\Ai\Tier\ConfiguredTiers;
use App\Entity\Calendar;
use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\ScheduleFrequency;
use App\Enum\TaskNotifyMode;
use App\Enum\TaskTrigger;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Schedule\ScheduleComputer;
use App\Schedule\ScheduledTaskFormMapper;
use App\Schedule\ScheduledTaskFormModel;
use App\Schedule\Trigger\InvalidTriggerConfigException;
use App\Schedule\Trigger\TriggerConfigurator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for ScheduledTaskFormMapper's tier mapping.
 */
final class ScheduledTaskFormMapperTest extends TestCase
{
    private function mapper(ConfiguredTiers $configuredTiers): ScheduledTaskFormMapper
    {
        return new ScheduledTaskFormMapper(new ScheduleComputer(), $configuredTiers, new TriggerConfigurator($this->createStub(FeedRepository::class), $this->createStub(CalendarRepository::class)));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{platform: string, model: string, options: array<string, mixed>, reasoning: array<string, array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}>|null, privacy: string, label: string, description: string, quota_multiplier: float, is_default: bool, inline_memory: bool, vision: bool}
     */
    private function tierRow(array $overrides = []): array
    {
        return array_merge([
            'platform' => 'mistral',
            'model' => 'mistral-small-latest',
            'options' => [],
            'reasoning' => null,
            'privacy' => 'public',
            'label' => 'Fast',
            'description' => '',
            'quota_multiplier' => 1.0,
            'is_default' => false,
            'inline_memory' => true,
            'vision' => false,
        ], $overrides);
    }

    private function multiTier(): ConfiguredTiers
    {
        return new ConfiguredTiers([
            'fast' => $this->tierRow(['is_default' => true]),
            'medium' => $this->tierRow(['model' => 'mistral-large-latest']),
        ]);
    }

    public function testApplyToModelKeepsTheStoredTierWhenStillConfigured(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');
        $task->setModel('medium');

        $model = $this->mapper($this->multiTier())->applyToModel($task);

        self::assertSame('medium', $model->model);
    }

    public function testApplyToModelResolvesToTheDefaultWhenTierNoLongerConfigured(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');
        $task->setModel('expert'); // not present in the fast+medium config below

        $model = $this->mapper($this->multiTier())->applyToModel($task);

        self::assertSame('fast', $model->model);
    }

    public function testApplyToModelResolvesNullToTheDefault(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');

        $model = $this->mapper($this->multiTier())->applyToModel($task);

        self::assertSame('fast', $model->model);
    }

    public function testApplyToTaskWritesTheSelectedTier(): void
    {
        $task = new ScheduledTask();
        $model = new ScheduledTaskFormModel();
        $model->title = 'My task';
        $model->description = 'desc';
        $model->prompt = 'Do the thing';
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';
        $model->model = 'medium';

        $this->mapper($this->multiTier())->applyToTask($model, $task);

        self::assertSame('medium', $task->getModel());
    }

    public function testApplyToTaskUsesTheOwnerTimezone(): void
    {
        $task = (new ScheduledTask())->setOwner((new User())->setTimezone('Asia/Tokyo'));
        $model = new ScheduledTaskFormModel();
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';
        $model->model = 'medium';

        $this->mapper($this->multiTier())->applyToTask($model, $task);

        self::assertSame('Asia/Tokyo', $task->getTimezone());
        self::assertSame('+09:00', $task->getNextRunAt()?->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('P'));
    }

    public function testApplyToTaskFallsBackToTheSystemTimezoneWithoutOwnerTimezone(): void
    {
        $task = (new ScheduledTask())->setOwner(new User());
        $model = new ScheduledTaskFormModel();
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';
        $model->model = 'medium';

        $this->mapper($this->multiTier())->applyToTask($model, $task);

        self::assertSame(date_default_timezone_get(), $task->getTimezone());
    }

    public function testApplyToTaskResolvesToTheDefaultWhenSelectedTierIsNotConfigured(): void
    {
        $task = new ScheduledTask();
        $model = new ScheduledTaskFormModel();
        $model->title = 'My task';
        $model->description = 'desc';
        $model->prompt = 'Do the thing';
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';
        $model->model = 'expert'; // stale value, e.g. field was absent from a single-tier form

        // Only "fast" configured: "expert" must resolve down to it.
        $singleTier = new ConfiguredTiers(['fast' => $this->tierRow(['is_default' => true])]);
        $this->mapper($singleTier)->applyToTask($model, $task);

        self::assertSame('fast', $task->getModel());
    }

    // ──────────────────────────────────────────────────────────────
    //  reasoning modes
    // ──────────────────────────────────────────────────────────────

    /**
     * @return array{label: string, description: string, options: array<string, mixed>, is_internal: bool, is_default: bool}
     */
    private function mode(bool $isInternal = false): array
    {
        return ['label' => 'Mode', 'description' => '', 'options' => [], 'is_internal' => $isInternal, 'is_default' => false];
    }

    private function reasoningTiers(): ConfiguredTiers
    {
        return new ConfiguredTiers([
            'fast' => $this->tierRow(['is_default' => true]),
            'expert' => $this->tierRow([
                'model' => 'mistral-large-latest',
                'reasoning' => ['off' => $this->mode(true), 'deep' => $this->mode()],
            ]),
        ]);
    }

    public function testApplyToModelReadsTheStoredReasoningMode(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');
        $task->setModel('expert')->setReasoning('deep');

        $model = $this->mapper($this->reasoningTiers())->applyToModel($task);

        self::assertSame('deep', $model->reasoning);
    }

    public function testApplyToModelFallsBackToTheFirstDeclaredMode(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');
        $task->setModel('expert')->setReasoning('gone');

        $model = $this->mapper($this->reasoningTiers())->applyToModel($task);

        self::assertSame('off', $model->reasoning);
    }

    public function testApplyToModelLeavesReasoningNullForATierThatDeclaresNone(): void
    {
        $task = (new ScheduledTask())->setPrompt('p')->setTitle('t')->setCronExpression('0 8 * * *');
        $task->setModel('fast')->setReasoning('deep');

        $model = $this->mapper($this->reasoningTiers())->applyToModel($task);

        self::assertNull($model->reasoning);
    }

    public function testApplyToTaskWritesTheSelectedMode(): void
    {
        $task = new ScheduledTask();
        $model = $this->dailyModel();
        $model->model = 'expert';
        $model->reasoning = 'deep';

        $this->mapper($this->reasoningTiers())->applyToTask($model, $task);

        self::assertSame('deep', $task->getReasoning());
    }

    // an explicit name, so reordering the configuration later never silently changes an existing task
    public function testApplyToTaskStoresTheDefaultModeExplicitlyWhenNoneWasPicked(): void
    {
        $task = new ScheduledTask();
        $model = $this->dailyModel();
        $model->model = 'expert';
        $model->reasoning = null;

        $this->mapper($this->reasoningTiers())->applyToTask($model, $task);

        self::assertSame('off', $task->getReasoning());
    }

    public function testApplyToTaskClampsAModeTheSelectedTierDoesNotDeclare(): void
    {
        // the field lists every tier's modes; a stale pick must land on this tier's default
        $task = new ScheduledTask();
        $model = $this->dailyModel();
        $model->model = 'expert';
        $model->reasoning = 'from-another-tier';

        $this->mapper($this->reasoningTiers())->applyToTask($model, $task);

        self::assertSame('off', $task->getReasoning());
    }

    public function testApplyToTaskClampsReasoningToNullForATierThatDeclaresNone(): void
    {
        $task = new ScheduledTask();
        $model = $this->dailyModel();
        $model->model = 'fast';
        $model->reasoning = 'deep';

        $this->mapper($this->reasoningTiers())->applyToTask($model, $task);

        self::assertNull($task->getReasoning());
    }

    private function dailyModel(): ScheduledTaskFormModel
    {
        $model = new ScheduledTaskFormModel();
        $model->title = 'My task';
        $model->description = 'desc';
        $model->prompt = 'Do the thing';
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';

        return $model;
    }

    public function testApplyToTaskDefaultsWhenModelIsNull(): void
    {
        $task = new ScheduledTask();
        $model = new ScheduledTaskFormModel();
        $model->title = 'My task';
        $model->description = 'desc';
        $model->prompt = 'Do the thing';
        $model->frequency = ScheduleFrequency::DAILY;
        $model->time = '08:00';
        $model->model = null;

        $this->mapper($this->multiTier())->applyToTask($model, $task);

        self::assertSame('fast', $task->getModel());
    }

    public function testAFeedTriggerLeavesTheClockAloneAndComesBackAsTheFormSentIt(): void
    {
        $owner = new User();
        $feed = (new Feed())->setOwner($owner)->setLabel('Blog');
        $feeds = $this->createStub(FeedRepository::class);
        $feeds->method('find')->willReturn($feed);
        $mapper = new ScheduledTaskFormMapper(new ScheduleComputer(), $this->multiTier(), new TriggerConfigurator($feeds, $this->createStub(CalendarRepository::class)));

        $task = (new ScheduledTask())->setOwner($owner)->setCronExpression('0 8 * * *')->setNextRunAt(new \DateTimeImmutable('+1 day'))->setActive(false);
        $model = $this->dailyModel();
        $model->trigger = TaskTrigger::FEED;
        $model->frequency = null;
        $model->feedId = 12;
        $model->keywords = ['symfony'];

        $mapper->applyToTask($model, $task);

        self::assertSame(TaskTrigger::FEED, $task->getTriggerType());
        self::assertSame(['feed_id' => 12, 'keywords' => ['symfony']], $task->getTriggerConfig());
        self::assertNull($task->getCronExpression());
        self::assertNull($task->getNextRunAt());
        self::assertTrue($task->isActive());

        $back = $mapper->applyToModel($task);

        self::assertSame(TaskTrigger::FEED, $back->trigger);
        self::assertSame(12, $back->feedId);
        self::assertSame(['symfony'], $back->keywords);
        self::assertSame(ScheduleFrequency::DAILY, $back->frequency);
    }

    public function testACalendarTriggerDefaultsItsLeadTimeAndRefusesAForeignCalendar(): void
    {
        $calendars = $this->createStub(CalendarRepository::class);
        $calendars->method('find')->willReturn((new Calendar())->setOwner(new User()));
        $mapper = new ScheduledTaskFormMapper(new ScheduleComputer(), $this->multiTier(), new TriggerConfigurator($this->createStub(FeedRepository::class), $calendars));

        $task = (new ScheduledTask())->setOwner(new User());
        $model = $this->dailyModel();
        $model->trigger = TaskTrigger::CALENDAR;
        $mapper->applyToTask($model, $task);

        self::assertSame(['minutes_before' => 15], $task->getTriggerConfig());
        self::assertSame(15, $mapper->applyToModel($task)->minutesBefore);

        $model->calendarId = 3;

        try {
            $mapper->applyToTask($model, $task);
            self::fail('A calendar of another user was accepted.');
        } catch (InvalidTriggerConfigException $e) {
            self::assertSame('calendar_id', $e->field);
        }
    }

    public function testBackOnTheClockATaskDropsItsTriggerSettingsAndItsWebhook(): void
    {
        $task = (new ScheduledTask())
            ->setOwner(new User())
            ->setTriggerType(TaskTrigger::WEBHOOK)
            ->setWebhookTokenHash('hash')
            ->setTriggerCursor(['x' => 1]);

        $this->mapper($this->multiTier())->applyToTask($this->dailyModel(), $task);

        self::assertSame(TaskTrigger::SCHEDULE, $task->getTriggerType());
        self::assertNull($task->getWebhookTokenHash());
        self::assertNull($task->getTriggerCursor());
        self::assertNotNull($task->getNextRunAt());
    }

    /**
     * @return iterable<string, array{string, ScheduleFrequency, string}>
     */
    public static function crons(): iterable
    {
        yield 'daily' => ['30 7 * * *', ScheduleFrequency::DAILY, '30 7 * * *'];
        yield 'a single weekday' => ['0 9 * * 3', ScheduleFrequency::WEEKLY, '0 9 * * 3'];
        yield 'a range of weekdays' => ['0 9 * * 1-5', ScheduleFrequency::WEEKLY, '0 9 * * 1,2,3,4,5'];
        yield 'a list of weekdays' => ['0 9 * * 1,3,5', ScheduleFrequency::WEEKLY, '0 9 * * 1,3,5'];
        yield 'sunday as seven' => ['0 9 * * 7', ScheduleFrequency::WEEKLY, '0 9 * * 0'];
        yield 'every four hours' => ['10 */4 * * *', ScheduleFrequency::HOURLY, '10 */4 * * *'];
        yield 'every hour' => ['0 * * * *', ScheduleFrequency::HOURLY, '0 */1 * * *'];
        yield 'a day of the month' => ['0 8 15 * *', ScheduleFrequency::MONTHLY, '0 8 15 * *'];
        yield 'the last day of the month' => ['0 8 L * *', ScheduleFrequency::MONTHLY, '0 8 L * *'];
        yield 'an interval that is not a divisor of 24' => ['0 */5 * * *', ScheduleFrequency::CUSTOM, '0 */5 * * *'];
        yield 'a time range' => ['*/15 9-17 * * 1-5', ScheduleFrequency::CUSTOM, '*/15 9-17 * * 1-5'];
        yield 'a month' => ['0 8 1 6 *', ScheduleFrequency::CUSTOM, '0 8 1 6 *'];
        yield 'the 31st' => ['0 8 31 * *', ScheduleFrequency::CUSTOM, '0 8 31 * *'];
        yield 'a weekday and a day of the month' => ['0 8 1 * 1', ScheduleFrequency::CUSTOM, '0 8 1 * 1'];
    }

    #[DataProvider('crons')]
    public function testACronIsReadAsTheSimplestFrequencyAndWrittenBackWithoutLoss(string $cron, ScheduleFrequency $frequency, string $written): void
    {
        $mapper = $this->mapper($this->multiTier());
        $task = (new ScheduledTask())->setOwner(new User())->setCronExpression($cron)->setTimezone('Europe/Paris');
        $task->setTitle('t')->setPrompt('p');

        $model = $mapper->applyToModel($task);
        self::assertSame($frequency, $model->frequency);

        $mapper->applySchedule($model, $task);

        self::assertSame($written, $task->getCronExpression());
        self::assertSame('Europe/Paris', $task->getTimezone());
    }

    public function testACustomCronIsNotRewrittenWhateverTheFormSent(): void
    {
        $mapper = $this->mapper($this->multiTier());
        $task = (new ScheduledTask())->setOwner(new User())->setCronExpression('*/15 9-17 * * 1-5')->setTimezone('Asia/Tokyo');
        $model = $mapper->applyToModel($task);
        $model->time = '03:00';

        $mapper->applySchedule($model, $task);

        self::assertSame('*/15 9-17 * * 1-5', $task->getCronExpression());
        self::assertSame('Asia/Tokyo', $task->getTimezone());
        self::assertNotNull($task->getNextRunAt());
    }

    public function testACustomFrequencyNeedsACronToKeep(): void
    {
        $model = $this->dailyModel();
        $model->frequency = ScheduleFrequency::CUSTOM;

        $this->expectException(\InvalidArgumentException::class);

        $this->mapper($this->multiTier())->applySchedule($model, (new ScheduledTask())->setOwner(new User()));
    }

    public function testAnExplicitTimezoneWinsAndAnExistingOneIsNotOverwritten(): void
    {
        $mapper = $this->mapper($this->multiTier());
        $model = $this->dailyModel();
        $model->timezone = 'America/New_York';
        $task = (new ScheduledTask())->setOwner((new User())->setTimezone('Asia/Tokyo'));

        $mapper->applySchedule($model, $task);
        self::assertSame('America/New_York', $task->getTimezone());

        $model->timezone = null;
        $mapper->applySchedule($model, $task);
        self::assertSame('Asia/Tokyo', $task->getTimezone(), 'a new task without a timezone takes the owner\'s');
    }

    public function testTheEndDateIsTheLastSecondOfThatDayInTheTaskTimezone(): void
    {
        $mapper = $this->mapper($this->multiTier());
        $model = $this->dailyModel();
        $model->timezone = 'Asia/Tokyo';
        $model->endsOn = new \DateTimeImmutable('2099-03-10');
        $task = (new ScheduledTask())->setOwner(new User());

        $mapper->applySchedule($model, $task);

        self::assertSame('2099-03-10 23:59:59 +09:00', $task->getEndsAt()?->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s P'));
        self::assertSame('2099-03-10', $mapper->applyToModel($task)->endsOn?->format('Y-m-d'));
    }

    public function testTheNotificationModeAndMemoryRoundTrip(): void
    {
        $mapper = $this->mapper($this->multiTier());
        $model = $this->dailyModel();
        $model->notifyMode = TaskNotifyMode::WHEN_RELEVANT;
        $model->remember = true;
        $task = (new ScheduledTask())->setOwner(new User());

        $mapper->applyToTask($model, $task);

        self::assertSame(TaskNotifyMode::WHEN_RELEVANT, $task->getNotifyMode());
        self::assertTrue($task->isRemember());
        $back = $mapper->applyToModel($task);
        self::assertSame(TaskNotifyMode::WHEN_RELEVANT, $back->notifyMode);
        self::assertTrue($back->remember);
    }
}
