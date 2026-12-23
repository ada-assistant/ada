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

namespace App\Tests\Controller\Api\Web;

use App\Ai\Tier\TierLlm;
use App\Entity\ScheduledTask;
use App\Enum\ConversationSurface;
use App\Enum\PrivacyLevel;
use App\Enum\ScheduledTaskRunStatus;
use App\Enum\TaskTrigger;
use App\Factory\CalendarFactory;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\FeedFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\ScheduledTaskRunFactory;
use App\Factory\UserFactory;
use App\Message\RunScheduledTask;
use App\Schedule\Trigger\WebhookToken;
use App\Security\SecretCipher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ScheduledTaskApiTest extends WebTestCase
{
    use WebApiTestTrait;

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/scheduled-tasks');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheDetailCarriesStatsUpcomingRunsLabelAndCreationDate(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily('07:30')->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->success()->many(3)->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['run_count' => 4, 'success_count' => 3, 'silent_streak' => 0, 'silent_since' => null], $data['stats']);
        self::assertCount(3, $data['upcoming_run_at']);
        self::assertSame('07:30', (new \DateTimeImmutable($data['upcoming_run_at'][0]))->format('H:i'));
        self::assertNotEmpty($data['schedule_label']);
        self::assertNotEmpty($data['task']['created_at']);
        self::assertSame([], $data['sources_read']);
    }

    public function testAnInactiveTaskHasNoUpcomingRunAndAOneOffHasOne(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $paused = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'active' => false]);
        $oneOff = ScheduledTaskFactory::createOne(['owner' => $user, 'runAt' => new \DateTimeImmutable('+2 days')]);
        $past = ScheduledTaskFactory::createOne(['owner' => $user, 'runAt' => new \DateTimeImmutable('-2 days')]);

        self::assertSame([], $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$paused->getId())['upcoming_run_at']);
        self::assertCount(1, $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$oneOff->getId())['upcoming_run_at']);
        self::assertSame([], $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$past->getId())['upcoming_run_at']);
    }

    public function testASuccessRateWithoutRunsIsZeroOverZero(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::createOne(['owner' => $user]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());

        self::assertSame(['run_count' => 0, 'success_count' => 0, 'silent_streak' => 0, 'silent_since' => null], $data['stats']);
    }

    public function testTheSourcesAnswersReadAreListedWithTheirSyncStatus(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user, 'label' => 'Perso']);
        $feed = FeedFactory::createOne(['owner' => $user, 'label' => 'News']);
        $foreign = CalendarFactory::createOne(['label' => 'Not mine']);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);
        $task = ScheduledTaskFactory::createOne(['owner' => $user, 'conversation' => $conversation]);
        $step = static fn (string $type, int $id): array => ['tool' => 'x', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:01+00:00', 'ok' => true, 'sources' => [['type' => $type, 'id' => $id]]];
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [$step('calendar', $calendar->getId()), $step('feed', $feed->getId()), $step('calendar', $foreign->getId()), $step('calendar', 99999)]]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());

        self::assertSame(
            [['type' => 'calendar', 'id' => $calendar->getId(), 'label' => 'Perso', 'status' => 'unknown'], ['type' => 'feed', 'id' => $feed->getId(), 'label' => 'News', 'status' => 'unknown']],
            $data['sources_read'],
        );
    }

    public function testTheListCarriesTheLatestRunAndThePresets(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily('07:30')->create(['owner' => $user, 'title' => 'Mine']);
        ScheduledTaskFactory::createOne(['title' => 'Not mine']);
        ScheduledTaskRunFactory::createOne(['task' => $task]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks');

        self::assertResponseIsSuccessful();
        self::assertSame(['Mine'], array_column($data['tasks'], 'title'));
        self::assertSame('daily', $data['tasks'][0]['frequency']);
        self::assertSame('07:30', $data['tasks'][0]['time']);
        self::assertNotNull($data['tasks'][0]['latest_run']);
        self::assertContains('daily-briefing', array_column($data['presets'], 'id'));
    }

    public function testADailyTaskIsCreatedAndScheduled(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Briefing', $data['title']);
        self::assertSame('daily', $data['frequency']);
        self::assertSame('09:15', $data['time']);
        self::assertTrue($data['active']);
        self::assertNotNull($data['next_run_at']);
        $task = self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $data['id']);
        self::assertSame('15 9 * * *', $task->getCronExpression());
        self::assertSame($user->getId(), $task->getOwner()->getId());
    }

    public function testTheDescriptionIsOptional(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['description' => ''] + $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('', $data['description']);
    }

    public function testAWeeklyAndAOneOffTaskAreCreated(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $weekly = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['frequency' => 'weekly', 'weekdays' => [0, 6]] + $this->payload());
        self::assertResponseStatusCodeSame(201);
        self::assertSame([0, 6], $weekly['weekdays']);
        self::assertSame('Saturday and Sunday at 09:15', $weekly['schedule_label']);

        $at = (new \DateTimeImmutable('+2 days'))->format(\DATE_ATOM);
        $once = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['frequency' => 'once', 'once_at' => $at] + $this->payload());
        self::assertResponseStatusCodeSame(201);
        self::assertSame('once', $once['frequency']);
        self::assertNotNull($once['once_at']);
    }

    /**
     * @param array<string, mixed> $override
     * @param list<string>         $paths
     */
    #[DataProvider('invalidPayloads')]
    public function testValidationDependsOnTheFrequency(array $override, array $paths): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', $override + $this->payload());

        self::assertResponseStatusCodeSame(422);
        self::assertEqualsCanonicalizing($paths, array_column($data['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'blank title' => [['title' => ' '], ['title']];
        yield 'daily without a time' => [['time' => null], ['time']];
        yield 'weekly without a weekday' => [['frequency' => 'weekly'], ['weekdays']];
        yield 'hourly with an interval that does not divide the day' => [['frequency' => 'hourly', 'interval_hours' => 5, 'minute' => 0], ['interval_hours']];
        yield 'monthly on the 31st' => [['frequency' => 'monthly', 'day_of_month' => '31'], ['day_of_month']];
        yield 'an unknown timezone' => [['timezone' => 'Mars/Olympus'], ['timezone']];
        yield 'an end date in the past' => [['ends_on' => '2001-01-01'], ['ends_on']];
        yield 'a clock without a frequency' => [['frequency' => null], ['frequency']];
        yield 'a calendar without a lead time' => [['trigger' => 'calendar', 'frequency' => null], ['minutes_before']];
        yield 'a lead time over a day' => [['trigger' => 'calendar', 'minutes_before' => 1441], ['minutes_before']];
        yield 'too many keywords' => [['trigger' => 'feed', 'keywords' => array_map(strval(...), range(1, 11))], ['keywords']];
        yield 'a keyword too long' => [['trigger' => 'feed', 'keywords' => [str_repeat('a', 51)]], ['keywords[0]']];
        yield 'one-off without a date' => [['frequency' => 'once'], ['once_at']];
        yield 'one-off in the past' => [['frequency' => 'once', 'once_at' => '2001-01-01T00:00:00+00:00'], ['once_at']];
    }

    public function testTheNewFrequenciesTimezoneAndEndDateAreSaved(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $end = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');

        $hourly = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['frequency' => 'hourly', 'interval_hours' => 4, 'minute' => 15, 'timezone' => 'America/New_York', 'ends_on' => $end] + $this->payload());
        self::assertResponseStatusCodeSame(201);
        self::assertSame('America/New_York', $hourly['timezone']);
        self::assertSame($end, $hourly['ends_on']);
        self::assertSame([4, 15], [$hourly['interval_hours'], $hourly['minute']]);

        $monthly = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['frequency' => 'monthly', 'day_of_month' => 'last', 'time' => '08:00'] + $this->payload());
        self::assertResponseStatusCodeSame(201);
        self::assertSame('last', $monthly['day_of_month']);

        $task = self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $hourly['id']);
        self::assertSame('15 */4 * * *', $task->getCronExpression());
        self::assertNotNull($task->getEndsAt());
    }

    public function testACustomCronSurvivesASaveAndKeepsItsTimezone(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::createOne(['owner' => $user, 'cronExpression' => '*/15 9-17 * * 1-5', 'runAt' => null, 'timezone' => 'Asia/Tokyo']);

        $shown = $this->api($client, 'GET', '/api/web/scheduled-tasks');
        self::assertSame('custom', $shown['tasks'][0]['frequency']);

        $updated = $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), ['title' => 'Renamed', 'frequency' => 'custom'] + $this->payload());
        self::assertResponseIsSuccessful();
        self::assertSame('custom', $updated['frequency']);
        self::assertSame('Asia/Tokyo', $updated['timezone']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertSame('*/15 9-17 * * 1-5', $em->find(ScheduledTask::class, $task->getId())->getCronExpression());
    }

    public function testACustomFrequencyIsRefusedOnATaskWithoutACron(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'cronExpression' => null, 'runAt' => new \DateTimeImmutable('+1 day')]);

        $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), ['frequency' => 'custom'] + $this->payload());

        self::assertResponseStatusCodeSame(422);
    }

    public function testThePreviewSaysWhatWouldBeSavedWithoutSavingIt(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/preview', ['frequency' => 'weekly', 'weekdays' => [1, 2, 3, 4, 5], 'time' => '09:00', 'timezone' => 'Europe/Paris']);

        self::assertResponseIsSuccessful();
        self::assertSame('Monday to Friday at 09:00', $data['label']);
        self::assertCount(3, $data['upcoming_run_at']);
        self::assertSame('09:00', (new \DateTimeImmutable($data['upcoming_run_at'][0]))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i'));
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ScheduledTask::class)->count([]));
    }

    public function testThePreviewRefusesAnIncompleteScheduleAndACustomOne(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/preview', ['frequency' => 'weekly', 'time' => '09:00']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['weekdays'], array_column($data['violations'], 'propertyPath'));

        $this->api($client, 'POST', '/api/web/scheduled-tasks/preview', ['frequency' => 'custom']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnEndedTaskCannotBeResumed(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'active' => false, 'nextRunAt' => null, 'endsAt' => new \DateTimeImmutable('-1 day')]);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/toggle');

        self::assertResponseStatusCodeSame(409);
    }

    public function testAnUnknownTierAndModeAreClamped(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['model' => 'ghost', 'reasoning' => 'ghost'] + $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertNotSame('ghost', $data['model']);
        self::assertNotSame('ghost', $data['reasoning']);
    }

    public function testATaskIsShownUpdatedAndDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        ScheduledTaskRunFactory::createMany(2, ['task' => $task]);

        $shown = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('latest_result', $shown);

        $updated = $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), ['title' => 'Renamed', 'frequency' => 'weekly', 'weekdays' => [3]] + $this->payload());
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $updated['title']);
        self::assertSame([3], $updated['weekdays']);

        $this->api($client, 'DELETE', '/api/web/scheduled-tasks/'.$task->getId());
        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(ScheduledTask::class, $task->getId()));
    }

    public function testToggleFlipsTheTaskAndRecomputesALostNextRun(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'active' => false, 'nextRunAt' => null]);

        $on = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/toggle');
        self::assertResponseIsSuccessful();
        self::assertTrue($on['active']);
        self::assertNotNull($on['next_run_at']);

        $off = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/toggle');
        self::assertFalse($off['active']);
    }

    public function testRunQueuesAnExecution(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::createOne(['owner' => $user]);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/run');

        self::assertResponseStatusCodeSame(202);
        self::assertQueuedMessageCount(1, 'chat');
        $messages = array_map(static fn ($e) => $e->getMessage(), self::getQueuedMessages('chat'));
        self::assertInstanceOf(RunScheduledTask::class, $messages[0]);
        self::assertSame($task->getId(), $messages[0]->taskId);
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersTaskIsForbidden(string $method, string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $task = ScheduledTaskFactory::createOne();

        $this->api($client, $method, '/api/web/scheduled-tasks/'.$task->getId().$suffix, 'PUT' === $method ? $this->payload() : null);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'show' => ['GET', ''];
        yield 'update' => ['PUT', ''];
        yield 'delete' => ['DELETE', ''];
        yield 'toggle' => ['POST', '/toggle'];
        yield 'run' => ['POST', '/run'];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'title' => 'Briefing',
            'description' => 'Every morning',
            'prompt' => 'Brief me',
            'frequency' => 'daily',
            'time' => '09:15',
        ];
    }

    public function testAFeedTaskIsCreatedWithoutAClock(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['trigger' => 'feed', 'feed_id' => $feed->getId(), 'keywords' => [' Symfony ', 'symfony', 'PHP'], 'frequency' => null, 'time' => null] + $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('feed', $data['trigger']);
        self::assertSame($feed->getId(), $data['feed_id']);
        self::assertSame(['Symfony', 'PHP'], $data['keywords']);
        self::assertNull($data['next_run_at']);
        self::assertTrue($data['active']);

        $task = self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $data['id']);
        self::assertSame(TaskTrigger::FEED, $task->getTriggerType());
        self::assertNull($task->getCronExpression());
        self::assertNull($task->getRunAt());

        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$data['id']);
        self::assertSame([], $detail['upcoming_run_at']);
        self::assertSame('On a new article', $detail['schedule_label']);
        self::assertSame(['type' => 'feed', 'id' => $feed->getId(), 'label' => $feed->getLabel(), 'status' => 'unknown'], $detail['trigger_source']);
    }

    public function testACalendarTaskKeepsItsLeadTimeAndWatchesEveryCalendarByDefault(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['trigger' => 'calendar', 'minutes_before' => 30] + $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('calendar', $data['trigger']);
        self::assertNull($data['calendar_id']);
        self::assertSame(30, $data['minutes_before']);
        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$data['id']);
        self::assertSame('30 min before an event', $detail['schedule_label']);
        self::assertNull($detail['trigger_source']);
    }

    public function testASourceOfAnotherUserIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $feed = FeedFactory::createOne();
        $calendar = CalendarFactory::createOne();

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['trigger' => 'feed', 'feed_id' => $feed->getId()] + $this->payload());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['feed_id'], array_column($data['violations'], 'propertyPath'));

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['trigger' => 'calendar', 'minutes_before' => 10, 'calendar_id' => $calendar->getId()] + $this->payload());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['calendar_id'], array_column($data['violations'], 'propertyPath'));

        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ScheduledTask::class)->count());
    }

    public function testChangingTheTriggerForgetsWhatThePreviousOneSaw(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED, ['feed_id' => $feed->getId()])->create(['owner' => $user, 'triggerCursor' => ['feeds' => ['f1' => ['a']]]]);
        $same = ['trigger' => 'feed', 'feed_id' => $feed->getId()] + $this->payload();

        $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), $same);
        self::assertNotNull($this->reloadTask($task)->getTriggerCursor());

        $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), ['feed_id' => null] + $same);
        self::assertNull($this->reloadTask($task)->getTriggerCursor());

        $data = $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$task->getId(), $this->payload());
        self::assertSame('schedule', $data['trigger']);
        self::assertNotNull($data['next_run_at']);
        self::assertNull($data['feed_id']);
    }

    public function testResumingAPolledTaskStartsFromNow(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['owner' => $user, 'active' => false, 'triggerCursor' => ['feeds' => ['f1' => ['a']]]]);

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/toggle');

        self::assertTrue($data['active']);
        self::assertNull($data['next_run_at']);
        self::assertNull($this->reloadTask($task)->getTriggerCursor());
    }

    public function testTheWebhookUrlIsAnsweredOnceAndOnlyItsHashIsKept(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $task = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['trigger' => 'webhook'] + $this->payload());
        self::assertFalse($task['has_webhook_token']);
        self::assertSame('On a webhook call', $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task['id'])['schedule_label']);

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task['id'].'/webhook-token');

        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('#^https?://[^/]+/webhooks/tasks/[A-Za-z0-9_-]{43}$#', $data['url']);
        $token = substr($data['url'], strrpos($data['url'], '/') + 1);
        $stored = self::getContainer()->get(EntityManagerInterface::class)->find(ScheduledTask::class, $task['id']);
        self::assertSame(WebhookToken::hash($token), $stored->getWebhookTokenHash());

        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task['id']);
        self::assertTrue($detail['task']['has_webhook_token']);
        self::assertStringNotContainsString($token, json_encode($detail, \JSON_THROW_ON_ERROR));

        $client->request('POST', '/webhooks/tasks/'.$token, content: 'hello');
        self::assertResponseStatusCodeSame(202);
    }

    public function testReplacingTheWebhookUrlNeedsARecentLoginAndCutsTheOldOne(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['owner' => $user, 'webhookTokenHash' => WebhookToken::hash('old-token-old-token-old-token')]);

        $client->loginUser($user);
        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/webhook-token');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('reauth_required', $data['code']);

        $client->getCookieJar()->clear();
        $this->api($client, 'POST', '/api/web/login', ['username' => 'user@example.com', 'password' => 'password']);
        self::assertResponseIsSuccessful();
        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/webhook-token');
        self::assertResponseIsSuccessful();

        $client->request('POST', '/webhooks/tasks/old-token-old-token-old-token');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', substr($data['url'], strpos($data['url'], '/webhooks/')));
        self::assertResponseStatusCodeSame(202);
    }

    public function testAWebhookUrlOnlyExistsForAWebhookTaskAndGoesWithIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $clock = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        $hooked = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['owner' => $user, 'webhookTokenHash' => WebhookToken::hash('token')]);
        $foreign = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create();

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$clock->getId().'/webhook-token');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_a_webhook_task', $data['code']);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$foreign->getId().'/webhook-token');
        self::assertResponseStatusCodeSame(403);

        $data = $this->api($client, 'PUT', '/api/web/scheduled-tasks/'.$hooked->getId(), $this->payload());
        self::assertFalse($data['has_webhook_token']);
        self::assertNull($this->reloadTask($hooked)->getWebhookTokenHash());
    }

    public function testARunSaysWhatStartedIt(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task, 'triggerType' => TaskTrigger::WEBHOOK, 'triggerPayload' => '{"secret":"body"}', 'startedAt' => new \DateTimeImmutable('-1 hour')]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs');

        self::assertEqualsCanonicalizing(['manual', 'webhook'], array_column($data['runs'], 'trigger'));
        // the list never carries what set a run off; only the run's own page does
        self::assertStringNotContainsString('secret', json_encode($data, \JSON_THROW_ON_ERROR));
    }

    public function testTheRunsArePagedByCursorAndFilteredByStatus(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->success()->many(21)->create(['task' => $task]);
        $failed = ScheduledTaskRunFactory::new()->failed()->create(['task' => $task]);

        $first = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs');
        self::assertCount(20, $first['runs']);
        self::assertTrue($first['has_more']);
        self::assertSame($failed->getId(), $first['runs'][0]['id']);

        $second = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs?before='.$first['runs'][19]['id']);
        self::assertCount(2, $second['runs']);
        self::assertFalse($second['has_more']);

        $failures = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs?status=failure');
        self::assertSame([$failed->getId()], array_column($failures['runs'], 'id'));

        $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs?status=bogus');
        self::assertResponseStatusCodeSame(422);
    }

    public function testARunPageCarriesItsBubbleItsPayloadAsTextAndItsNeighbours(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['owner' => $user, 'conversation' => ConversationFactory::createOne(['owner' => $user])]);
        $older = ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        $bubble = ChatMessageFactory::new()->assistant()->create(['conversation' => $task->getConversation(), 'content' => 'The **answer**']);
        $run = ScheduledTaskRunFactory::new()->success()->create(['task' => $task, 'message' => $bubble, 'triggerType' => TaskTrigger::WEBHOOK, 'triggerPayload' => '<b>{"build":"ok"}</b>']);
        $newer = ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs/'.$run->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('The **answer**', $data['message']['content']);
        self::assertSame('<b>{"build":"ok"}</b>', $data['trigger_payload']);
        self::assertSame([$older->getId(), $newer->getId()], [$data['previous_id'], $data['next_id']]);

        $old = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs/'.$older->getId());
        self::assertNull($old['message']);
        self::assertNotEmpty($old['output']);
        self::assertNull($old['previous_id']);
    }

    public function testARunIsOnlyReachableThroughItsOwnTaskAndOwner(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $mine = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        $other = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        $foreign = ScheduledTaskRunFactory::new()->success()->create(['task' => ScheduledTaskFactory::new()->daily()->create(['owner' => UserFactory::createOne()])]);
        $ofOther = ScheduledTaskRunFactory::new()->success()->create(['task' => $other]);

        foreach ([$foreign, $ofOther] as $run) {
            $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$mine->getId().'/runs/'.$run->getId());
            self::assertResponseStatusCodeSame(404);
            $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$mine->getId().'/runs/'.$run->getId().'/retry');
            self::assertResponseStatusCodeSame(404);
        }

        $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$foreign->getTask()->getId().'/runs');
        self::assertResponseStatusCodeSame(403);
    }

    public function testARetryReplaysWhatStartedTheRunAndRefusesARunningOne(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::WEBHOOK)->create(['owner' => $user]);
        $run = ScheduledTaskRunFactory::new()->failed()->create(['task' => $task, 'triggerType' => TaskTrigger::WEBHOOK, 'triggerPayload' => '{"build":"ok"}']);
        $running = ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/runs/'.$run->getId().'/retry');
        self::assertResponseStatusCodeSame(202);

        self::assertQueuedMessageCount(1, 'chat');
        $message = self::getQueuedMessages('chat')[0]->getMessage();
        self::assertInstanceOf(RunScheduledTask::class, $message);
        self::assertSame($task->getId(), $message->taskId);
        self::assertNull($message->scheduledFor);
        self::assertSame(TaskTrigger::WEBHOOK, $message->trigger);
        self::assertSame('{"build":"ok"}', self::getContainer()->get(SecretCipher::class)->decrypt((string) $message->payload));
        self::assertStringNotContainsString('build', (string) $message->payload);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/runs/'.$running->getId().'/retry');
        self::assertResponseStatusCodeSame(409);
    }

    public function testTheNotificationModeAndMemoryAreSavedAndReturned(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $created = $this->api($client, 'POST', '/api/web/scheduled-tasks', ['notify' => 'when_relevant', 'remember' => true] + $this->payload());

        self::assertResponseStatusCodeSame(201);
        self::assertSame('when_relevant', $created['notify']);
        self::assertTrue($created['remember']);

        $plain = $this->api($client, 'POST', '/api/web/scheduled-tasks', $this->payload());
        self::assertSame('always', $plain['notify']);
        self::assertFalse($plain['remember']);

        $this->api($client, 'POST', '/api/web/scheduled-tasks', ['notify' => 'sometimes'] + $this->payload());
        self::assertResponseStatusCodeSame(422);
    }

    public function testSilentRunsAreCountedAsFinishedAndFilterable(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $task]);
        $silent = ScheduledTaskRunFactory::new()->create(['task' => $task, 'status' => ScheduledTaskRunStatus::SILENT, 'output' => 'Price unchanged']);

        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());
        self::assertSame(['run_count' => 2, 'success_count' => 2], array_intersect_key($detail['stats'], ['run_count' => 1, 'success_count' => 1]));
        self::assertSame(1, $detail['stats']['silent_streak']);
        self::assertNotNull($detail['stats']['silent_since']);

        $list = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId().'/runs?status=silent');
        self::assertSame([$silent->getId()], array_column($list['runs'], 'id'));
        self::assertSame('silent', $list['runs'][0]['status']);
        self::assertSame('Price unchanged', $list['runs'][0]['excerpt']);
    }

    public function testTheNotebookIsShownAsTextAndCanBeCleared(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'remember' => true]);
        $task->saveNote('last price: 449 <b>', PrivacyLevel::PRIVATE, new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId());
        self::assertSame('last price: 449 <b>', $detail['note']['content']);

        $this->api($client, 'DELETE', '/api/web/scheduled-tasks/'.$task->getId().'/note');
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->api($client, 'GET', '/api/web/scheduled-tasks/'.$task->getId())['note']);
    }

    public function testAnotherUsersNotebookCannotBeCleared(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => UserFactory::createOne()]);

        $this->api($client, 'DELETE', '/api/web/scheduled-tasks/'.$task->getId().'/note');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheListSaysWhichRunIsInProgress(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $busy = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        $running = ScheduledTaskRunFactory::new()->running()->create(['task' => $busy]);
        $idle = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->success()->create(['task' => $idle]);

        $list = $this->api($client, 'GET', '/api/web/scheduled-tasks');
        $byId = array_column($list['tasks'], null, 'id');

        self::assertSame($running->getId(), $byId[$busy->getId()]['running_run_id']);
        self::assertNull($byId[$idle->getId()]['running_run_id']);

        $detail = $this->api($client, 'GET', '/api/web/scheduled-tasks/'.$busy->getId());
        self::assertSame($running->getId(), $detail['task']['running_run_id']);
    }

    public function testARunNowIsRefusedWhileOneIsGoing(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $task = ScheduledTaskFactory::new()->daily()->create(['owner' => $user]);
        ScheduledTaskRunFactory::new()->running()->create(['task' => $task]);

        $this->api($client, 'POST', '/api/web/scheduled-tasks/'.$task->getId().'/run');

        self::assertResponseStatusCodeSame(409);
        self::assertQueuedMessageCount(0, 'chat');
    }

    public function testTheUpcomingViewListsTheNextWeekAndLeavesOutWhatIsNotDue(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $daily = ScheduledTaskFactory::new()->daily('07:30')->create(['owner' => $user, 'title' => 'Briefing', 'timezone' => 'Europe/Paris']);
        $paused = ScheduledTaskFactory::new()->daily()->create(['owner' => $user, 'active' => false]);
        $feed = ScheduledTaskFactory::new()->triggeredBy(TaskTrigger::FEED)->create(['owner' => $user, 'title' => 'Watch']);
        $ended = ScheduledTaskFactory::new()->daily('08:00')->create(['owner' => $user, 'endsAt' => new \DateTimeImmutable('+1 day')]);
        ScheduledTaskFactory::new()->daily()->create(['owner' => UserFactory::createOne()]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/upcoming?days=7');

        self::assertResponseIsSuccessful();
        $ids = array_column($data['occurrences'], 'task_id');
        self::assertCount(7, array_filter($ids, static fn ($id) => $id === $daily->getId()));
        self::assertNotContains($paused->getId(), $ids);
        self::assertLessThanOrEqual(2, \count(array_filter($ids, static fn ($id) => $id === $ended->getId())));
        self::assertSame([$feed->getId()], array_column($data['event_tasks'], 'task_id'));
        $dailyOccurrence = current(array_filter(
            $data['occurrences'],
            static fn (array $occurrence): bool => $occurrence['task_id'] === $daily->getId(),
        ));
        self::assertIsArray($dailyOccurrence);
        self::assertSame('Europe/Paris', $dailyOccurrence['timezone']);
        $times = array_column($data['occurrences'], 'at');
        $sorted = $times;
        sort($sorted);
        self::assertSame($sorted, $times);
    }

    public function testTheUpcomingViewIsBounded(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        ScheduledTaskFactory::createOne(['owner' => $user, 'cronExpression' => '* * * * *', 'runAt' => null]);

        $data = $this->api($client, 'GET', '/api/web/scheduled-tasks/upcoming?days=500');

        self::assertCount(48, $data['occurrences']);
    }

    /**
     * Gives the container a model that answers $answer, whatever it is asked.
     */
    private function modelAnswers(string $answer): void
    {
        $llm = $this->createStub(TierLlm::class);
        $llm->method('invoke')->willReturn($answer);
        self::getContainer()->set(TierLlm::class, $llm);
    }

    public function testASentenceBecomesADraftThatSavesNothing(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $this->modelAnswers('{"title":"Digest","prompt":"Summarise the news","frequency":"weekly","time":"09:00","weekdays":[1,2,3,4,5]}');

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['text' => 'every weekday at 9, summarise the news']);

        self::assertResponseIsSuccessful();
        self::assertSame('weekly', $data['draft']['frequency']);
        self::assertSame([1, 2, 3, 4, 5], $data['draft']['weekdays']);
        self::assertSame('Summarise the news', $data['draft']['prompt']);
        self::assertContains('frequency', $data['understood']);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ScheduledTask::class)->count([]));
    }

    public function testAMessageOfAConversationBecomesADraftOnTheConversationsTier(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $conversation = ConversationFactory::createOne(['owner' => $user, 'model' => 'medium']);
        $message = ChatMessageFactory::new()->user()->create(['conversation' => $conversation, 'content' => 'Weather in Lyon every morning']);
        $this->modelAnswers('{"prompt":"Give the weather in Lyon","frequency":"daily","time":"07:00"}');

        $data = $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['message_id' => $message->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame('Give the weather in Lyon', $data['draft']['prompt']);
        self::assertSame('medium', $data['draft']['model']);
    }

    public function testADraftNeedsExactlyOneSource(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', []);
        self::assertResponseStatusCodeSame(422);
        $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['text' => 'x', 'message_id' => 1]);
        self::assertResponseStatusCodeSame(422);
        $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['text' => str_repeat('a', 2001)]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAMessageOfSomeoneElseOrOfAConversationThatCannotBeScheduledIsNotFound(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $foreign = ChatMessageFactory::new()->user()->create(['conversation' => ConversationFactory::createOne(['owner' => UserFactory::createOne()])]);
        $temporary = ChatMessageFactory::new()->user()->create(['conversation' => ConversationFactory::createOne(['owner' => $user, 'temporary' => true])]);
        $scheduled = ChatMessageFactory::new()->assistant()->create(['conversation' => ConversationFactory::createOne(['owner' => $user, 'type' => \App\Enum\ConversationType::SCHEDULED])]);
        $terminal = ChatMessageFactory::new()->user()->create(['conversation' => ConversationFactory::createOne(['owner' => $user, 'surface' => ConversationSurface::CLI])]);

        foreach ([$foreign, $temporary, $scheduled, $terminal, null] as $message) {
            $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['message_id' => $message?->getId() ?? 999999]);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testDraftsAreLimitedPerUser(): void
    {
        $client = self::createClient();
        // the limiter lives in the container's cache: a rebooted kernel would forget every request
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->modelAnswers('{}');

        for ($i = 0; $i < 10; ++$i) {
            $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['text' => 'x']);
            self::assertResponseIsSuccessful();
        }
        $this->api($client, 'POST', '/api/web/scheduled-tasks/draft', ['text' => 'x']);

        self::assertResponseStatusCodeSame(429);
    }

    private function reloadTask(ScheduledTask $task): ScheduledTask
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(ScheduledTask::class, $task->getId());
    }
}
