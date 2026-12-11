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

use App\Entity\Feed;
use App\Factory\ChatMessageFactory;
use App\Factory\ConversationFactory;
use App\Factory\FeedFactory;
use App\Factory\ScheduledTaskFactory;
use App\Factory\UserFactory;
use App\Feed\FeedReader;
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
final class FeedApiTest extends WebTestCase
{
    use WebApiTestTrait;

    private const string RSS = '<?xml version="1.0"?><rss version="2.0"><channel><title>Blog</title><item><title>Hello</title><link>https://blog.example.test/1</link></item></channel></rss>';

    public function testItRequiresAuthentication(): void
    {
        $client = self::createClient();

        $this->api($client, 'GET', '/api/web/feeds');
        self::assertResponseStatusCodeSame(401);

        $this->api($client, 'GET', '/api/web/feeds/discover?url=https://a.test');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListIsScopedToTheOwner(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        FeedFactory::createOne(['owner' => $user, 'label' => 'Mine', 'url' => 'https://blog.example.test/rss']);
        FeedFactory::createOne(['label' => 'Not mine']);

        $data = $this->api($client, 'GET', '/api/web/feeds');

        self::assertResponseIsSuccessful();
        self::assertSame(['Mine'], array_column($data['feeds'], 'label'));
        self::assertSame('https://blog.example.test/rss', $data['feeds'][0]['url']);
    }

    public function testDiscoverReturnsAnEmptyListWithoutAUrl(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'GET', '/api/web/feeds/discover');

        self::assertResponseIsSuccessful();
        self::assertSame(['feeds' => []], $data);
    }

    public function testDiscoverListsTheFeedsAPageAdvertises(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $html = '<html><head><link rel="alternate" type="application/rss+xml" title="Blog" href="https://blog.example.test/rss"></head></html>';
        $this->feedResponds(new MockResponse($html, ['response_headers' => ['content-type' => 'text/html']]));

        $data = $this->api($client, 'GET', '/api/web/feeds/discover?url='.urlencode('https://1.1.1.1/blog'));

        self::assertResponseIsSuccessful();
        self::assertSame([['url' => 'https://blog.example.test/rss', 'title' => 'Blog']], $data['feeds']);
    }

    public function testAFeedIsCreatedOnceItIsRead(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->feedResponds(new MockResponse(self::RSS));

        $data = $this->api($client, 'POST', '/api/web/feeds', ['label' => 'Blog', 'url' => 'https://blog.example.test/rss']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('https://blog.example.test/rss', $data['url']);
        self::assertSame('ok', $data['sync']['status']);
        self::assertSame(1, $data['sync']['item_count']);
        self::assertNotEmpty($data['created_at']);
    }

    public function testAnUnreadableFeedIsRefusedAndNothingIsSaved(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $client->loginUser(UserFactory::createOne());
        $this->feedResponds(new MockResponse('', ['http_code' => 500]));

        $data = $this->api($client, 'POST', '/api/web/feeds', ['label' => 'Blog', 'url' => 'https://blog.example.test/rss']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['url'], array_column($data['violations'], 'propertyPath'));
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Feed::class)->count([]));
    }

    public function testValidation(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());

        $data = $this->api($client, 'POST', '/api/web/feeds', ['label' => '', 'url' => 'ftp://a.test']);

        self::assertResponseStatusCodeSame(422);
        self::assertEqualsCanonicalizing(['label', 'url'], array_column($data['violations'], 'propertyPath'));
    }

    public function testAFeedIsUpdatedAndDeleted(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse(self::RSS));

        $data = $this->api($client, 'PUT', '/api/web/feeds/'.$feed->getId(), ['label' => 'Renamed', 'url' => 'https://blog.example.test/atom']);
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $data['label']);

        $id = $feed->getId();
        $this->api($client, 'DELETE', '/api/web/feeds/'.$id);
        self::assertResponseStatusCodeSame(204);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->find(Feed::class, $id));
    }

    #[DataProvider('foreignAccessCases')]
    public function testAnotherUsersFeedIsForbidden(string $method): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $feed = FeedFactory::createOne();

        $this->api($client, $method, '/api/web/feeds/'.$feed->getId(), 'PUT' === $method ? ['label' => 'x', 'url' => 'https://a.test/rss'] : null);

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

    public function testTheDetailShowsTheFiveNewestEntries(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $items = '';
        for ($i = 1; $i <= 7; ++$i) {
            $items .= \sprintf('<item><title>Post %d</title><link>https://blog.example.test/%d</link><pubDate>%s</pubDate></item>', $i, $i, (new \DateTimeImmutable('2026-09-0'.$i))->format(\DATE_RFC2822));
        }
        $this->feedResponds(new MockResponse('<?xml version="1.0"?><rss version="2.0"><channel><title>Blog</title>'.$items.'</channel></rss>'));

        $data = $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(['Post 7', 'Post 6', 'Post 5', 'Post 4', 'Post 3'], array_column($data['entries'], 'title'));
        self::assertSame('ok', $data['feed']['sync']['status']);
        self::assertSame(7, $data['feed']['sync']['item_count']);
    }

    public function testAnUnreadableFeedStillAnswersWithItsErrorState(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse('<html></html>'));

        $data = $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());

        self::assertResponseIsSuccessful();
        self::assertSame([], $data['entries']);
        self::assertSame('error', $data['feed']['sync']['status']);
        self::assertSame('invalid_document', $data['feed']['sync']['error']);
    }

    public function testRefreshReadsTheFeedAgain(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse('', ['http_code' => 500]), new MockResponse(self::RSS));
        $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());

        $data = $this->api($client, 'POST', '/api/web/feeds/'.$feed->getId().'/refresh');

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $data['feed']['sync']['status']);
        self::assertSame(['Hello'], array_column($data['entries'], 'title'));
    }

    public function testTheDetailListsTheTasksThatReadTheFeed(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $conversation = ConversationFactory::new()->scheduled()->create(['owner' => $user]);
        ScheduledTaskFactory::createOne(['owner' => $user, 'title' => 'Press review', 'conversation' => $conversation]);
        ChatMessageFactory::new()->assistant()->create(['conversation' => $conversation, 'steps' => [
            ['tool' => 'rss_list_entries', 'detail' => null, 'started_at' => '2026-10-05T10:00:00+00:00', 'ended_at' => '2026-10-05T10:00:01+00:00', 'ok' => true, 'sources' => [['type' => 'feed', 'id' => $feed->getId()]]],
        ]]);
        $this->feedResponds(new MockResponse(self::RSS));

        $data = $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());

        self::assertSame(['Press review'], array_column($data['used_by'], 'title'));
    }

    #[DataProvider('foreignRoutes')]
    public function testAnotherUsersFeedDetailIsForbidden(string $method, string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne());
        $feed = FeedFactory::createOne();

        $this->api($client, $method, '/api/web/feeds/'.$feed->getId().$suffix);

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

    public function testFeedChecksAreRateLimited(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = UserFactory::createOne();
        $client->loginUser($user);
        $feed = FeedFactory::createOne(['owner' => $user]);
        $this->feedResponds(new MockResponse(self::RSS));

        for ($i = 0; $i < 20; ++$i) {
            $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());
            self::assertResponseIsSuccessful();
        }

        $data = $this->api($client, 'GET', '/api/web/feeds/'.$feed->getId());

        self::assertResponseStatusCodeSame(429);
        self::assertSame('too_many_requests', $data['code']);
    }

    // a real reader over a canned response: the reader is final, so it cannot be stubbed
    private function feedResponds(MockResponse ...$responses): void
    {
        self::getContainer()->set(FeedReader::class, new FeedReader(new NullLogger(), new GuardedFetcher(new MockHttpClient($responses)), self::getContainer()->get(SourceSyncRecorder::class)));
    }
}
