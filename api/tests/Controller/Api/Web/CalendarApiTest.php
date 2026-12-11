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

use App\Calendar\CalendarFeedReader;
use App\Entity\Calendar;
use App\Entity\ChatMessage;
use App\Entity\User;
use App\Factory\CalendarFactory;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\UserFactory;
use App\Http\GuardedFetcher;
use App\Integration\SourceSyncRecorder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class CalendarApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private const string ICS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\nEND:VCALENDAR\r\n";

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/calendars');

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListNeverCarriesTheSecretUrl(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        CalendarFactory::createOne(['owner' => $user, 'label' => 'Work', 'url' => 'https://cal.example.test/private-token/basic.ics']);
        CalendarFactory::createOne(['label' => 'Not mine']);

        $this->api($client, 'GET', '/api/web/calendars');
        $body = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"label":"Work"', $body);
        self::assertStringContainsString('cal.example.test', $body);
        self::assertStringNotContainsString('private-token', $body);
        self::assertStringNotContainsString('Not mine', $body);
    }

    public function testACalendarIsCreatedOnceItsFeedIsRead(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $this->feedResponds(new MockResponse(self::ICS));

        $data = $this->api($client, 'POST', '/api/web/calendars', ['label' => ' Work ', 'url' => 'https://cal.example.test/a.ics']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Work', $data['label']);
        self::assertSame('cal.example.test', $data['url_host']);
        self::assertArrayNotHasKey('url', $data);
        self::assertSame('ok', $data['sync']['status']);
        self::assertNull($data['sync']['error']);
        self::assertNotEmpty($data['created_at']);
        $calendar = self::getContainer()->get(EntityManagerInterface::class)->find(Calendar::class, $data['id']);
        self::assertNotNull($calendar->getLastCheckedAt());
        self::assertSame('https://cal.example.test/a.ics', $calendar->getUrl());
    }

    public function testTheListReportsAnUnknownSyncUntilTheFirstRead(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        CalendarFactory::createOne(['owner' => $user]);

        $data = $this->api($client, 'GET', '/api/web/calendars');

        self::assertSame('unknown', $data['calendars'][0]['sync']['status']);
        self::assertNull($data['calendars'][0]['sync']['checked_at']);
    }

    public function testARejectedUpdateDoesNotMarkTheStoredCalendarAsFailing(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user, 'url' => 'https://cal.example.test/keep.ics']);
        $this->feedResponds(new MockResponse('nope', ['http_code' => 404]));

        $this->api($client, 'PUT', '/api/web/calendars/'.$calendar->getId(), ['label' => 'x', 'url' => 'https://cal.example.test/broken.ics']);

        self::assertResponseStatusCodeSame(422);
        $stored = self::getContainer()->get(EntityManagerInterface::class)->find(Calendar::class, $calendar->getId());
        self::assertNull($stored->getLastError());
    }

    public function testAnUnreadableFeedIsRefusedAndNothingIsSaved(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->feedResponds(new MockResponse('nope', ['http_code' => 404]));

        $data = $this->api($client, 'POST', '/api/web/calendars', ['label' => 'Work', 'url' => 'https://cal.example.test/a.ics']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['url'], array_column($data['violations'], 'propertyPath'));
        self::assertStringContainsString('HTTP 404', $data['violations'][0]['title']);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Calendar::class)->count([]));
    }

    public function testTheDetailShowsThisWeeksEventsAndOnlyTheTailOfTheUrl(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user, 'url' => 'https://cal.example.test/private-token/basic.ics']);
        $today = new \DateTimeImmutable('today 10:00');
        $nextMonth = $today->modify('+30 days');
        $this->feedResponds(new MockResponse($this->ics([
            ['today', 'Standup', $today, $today->modify('+30 minutes')],
            ['later', 'Offsite', $nextMonth, $nextMonth->modify('+1 hour')],
        ])));

        $data = $this->api($client, 'GET', '/api/web/calendars/'.$calendar->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['Standup'], array_column($data['events'], 'title'));
        self::assertSame('…/basic.ics', $data['url_tail']);
        self::assertArrayNotHasKey('url', $data['calendar']);
        self::assertStringNotContainsString('private-token', (string) json_encode($data));
        self::assertSame('ok', $data['calendar']['sync']['status']);
        self::assertSame(2, $data['calendar']['sync']['item_count']);
        self::assertSame([], $data['used_by']);
    }

    public function testAnUnreadableCalendarStillAnswersWithItsErrorState(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse('gone', ['http_code' => 404]));

        $data = $this->api($client, 'GET', '/api/web/calendars/'.$calendar->getId());

        self::assertResponseIsSuccessful();
        self::assertSame([], $data['events']);
        self::assertSame('error', $data['calendar']['sync']['status']);
        self::assertSame('HTTP 404', $data['calendar']['sync']['error']);
    }

    public function testRefreshReadsTheCalendarAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse('gone', ['http_code' => 500]), new MockResponse(self::ICS));
        $this->api($client, 'GET', '/api/web/calendars/'.$calendar->getId());

        $data = $this->api($client, 'POST', '/api/web/calendars/'.$calendar->getId().'/refresh');

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $data['calendar']['sync']['status']);
        self::assertNull($data['calendar']['sync']['error']);
    }

    public function testTheDetailListsTheTasksThatReadTheCalendar(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user]);
        $other = CalendarFactory::createOne(['owner' => $user]);
        $this->taskReading($user, 'Morning brief', 'calendar', $calendar->getId());
        $this->taskReading($user, 'Old digest', 'calendar', $calendar->getId(), new \DateTimeImmutable('-40 days'));
        $this->taskReading($user, 'Other source', 'calendar', $other->getId());
        $this->taskReading($user, 'A feed', 'feed', $calendar->getId());
        $this->feedResponds(new MockResponse(self::ICS));

        $data = $this->api($client, 'GET', '/api/web/calendars/'.$calendar->getId());

        self::assertSame(['Morning brief'], array_column($data['used_by'], 'title'));
        self::assertNotSame('', $data['used_by'][0]['schedule_label']);
    }

    #[DataProvider('foreignRoutes')]
    public function testAnotherUsersCalendarDetailIsForbidden(string $method, string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $calendar = CalendarFactory::createOne();

        $this->api($client, $method, '/api/web/calendars/'.$calendar->getId().$suffix);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignRoutes(): iterable
    {
        yield 'detail' => ['GET', ''];
        yield 'refresh' => ['POST', '/refresh'];
    }

    public function testValidateCountsTheUpcomingEventsWithoutSavingAnything(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $soon = new \DateTimeImmutable('+2 days 10:00');
        $this->feedResponds(new MockResponse($this->ics([
            ['a', 'A', $soon, $soon->modify('+1 hour')],
            ['b', 'B', $soon->modify('+1 day'), $soon->modify('+1 day +1 hour')],
            ['c', 'Past', new \DateTimeImmutable('-3 days'), new \DateTimeImmutable('-3 days +1 hour')],
        ])));

        $data = $this->api($client, 'POST', '/api/web/calendars/validate', ['url' => 'https://cal.example.test/a.ics']);

        self::assertResponseIsSuccessful();
        self::assertSame(['valid' => true, 'upcoming_count' => 2, 'error' => null], $data);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Calendar::class)->count([]));
    }

    public function testValidateReportsAFailedReadWithoutAnError(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->feedResponds(new MockResponse('nope', ['http_code' => 404]));

        $data = $this->api($client, 'POST', '/api/web/calendars/validate', ['url' => 'https://cal.example.test/a.ics']);

        self::assertResponseIsSuccessful();
        self::assertSame(['valid' => false, 'upcoming_count' => 0, 'error' => 'HTTP 404'], $data);
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('invalidValidationBodies')]
    public function testValidateRejectsAMalformedUrl(array $body): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/calendars/validate', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['url'], array_values(array_unique(array_column($data['violations'], 'propertyPath'))));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidValidationBodies(): iterable
    {
        yield 'blank' => [['url' => ' ']];
        yield 'plain http' => [['url' => 'http://a.test/a.ics']];
    }

    public function testSourceChecksAreRateLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->feedResponds(new MockResponse(self::ICS));

        for ($i = 0; $i < 20; ++$i) {
            $this->api($client, 'POST', '/api/web/calendars/validate', ['url' => 'https://cal.example.test/a.ics']);
            self::assertResponseIsSuccessful();
        }

        $data = $this->api($client, 'POST', '/api/web/calendars/validate', ['url' => 'https://cal.example.test/a.ics']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $data['code']);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>         $paths
     */
    #[DataProvider('invalidPayloads')]
    public function testValidation(array $body, array $paths): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/calendars', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($paths, array_column($data['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'blank label' => [['label' => ' ', 'url' => 'https://a.test/a.ics'], ['label']];
        yield 'missing url' => [['label' => 'Work'], ['url']];
        yield 'plain http url' => [['label' => 'Work', 'url' => 'http://a.test/a.ics'], ['url']];
    }

    public function testAnUpdateWithoutUrlKeepsTheStoredOne(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user, 'url' => 'https://cal.example.test/keep.ics']);
        $this->feedResponds(new MockResponse(self::ICS));

        $data = $this->api($client, 'PUT', '/api/web/calendars/'.$calendar->getId(), ['label' => 'Renamed']);

        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $data['label']);
        self::assertSame('https://cal.example.test/keep.ics', $calendar->getUrl());
    }

    public function testACalendarIsDeleted(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $calendar = CalendarFactory::createOne(['owner' => $user]);
        $id = $calendar->getId();

        $this->api($client, 'DELETE', '/api/web/calendars/'.$id);

        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(Calendar::class, $id));
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersCalendarIsForbidden(string $method): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $calendar = CalendarFactory::createOne();

        $this->api($client, $method, '/api/web/calendars/'.$calendar->getId(), 'PUT' === $method ? ['label' => 'x'] : null);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignAccessCases(): iterable
    {
        yield 'update' => ['PUT'];
        yield 'delete' => ['DELETE'];
    }

    /**
     * @param list<array{string, string, \DateTimeImmutable, \DateTimeImmutable}> $events uid, summary, start, end
     */
    private function ics(array $events): string
    {
        $body = '';
        foreach ($events as [$uid, $summary, $start, $end]) {
            $body .= "BEGIN:VEVENT\r\nUID:".$uid."\r\nSUMMARY:".$summary."\r\nDTSTART:".$start->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z')."\r\nDTEND:".$end->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z')."\r\nEND:VEVENT\r\n";
        }

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Ada//Test//EN\r\n".$body."END:VCALENDAR\r\n";
    }

    private function taskReading(User $owner, string $title, string $type, int $id, ?\DateTimeImmutable $at = null): void
    {
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $owner]);
        ScheduledTaskFactory::createOne(['owner' => $owner, 'title' => $title, 'conversation' => $conversation]);
        $message = ChatMessageFactory::new()->assistant()->create([
            'conversation' => $conversation,
            'steps' => [['tool' => 'x', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:01+00:00', 'ok' => true, 'sources' => [['type' => $type, 'id' => $id]]]],
        ]);

        // the entity stamps its own creation date: backdate it in SQL
        if (null !== $at) {
            self::getContainer()->get(EntityManagerInterface::class)
                ->createQuery('UPDATE '.ChatMessage::class.' m SET m.createdAt = :at WHERE m.id = :id')
                ->setParameter('at', $at)
                ->setParameter('id', $message->getId())
                ->execute();
        }
    }

    // a real reader over a canned response: the reader is final, so it cannot be stubbed
    private function feedResponds(MockResponse ...$responses): void
    {
        self::getContainer()->set(CalendarFeedReader::class, new CalendarFeedReader(new GuardedFetcher(new MockHttpClient($responses)), new NullLogger(), self::getContainer()->get(SourceSyncRecorder::class)));
    }
}
