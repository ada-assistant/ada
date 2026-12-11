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

namespace App\Tests\Schedule\Trigger;

use App\Entity\Feed;
use App\Entity\ScheduledTask;
use App\Entity\User;
use App\Enum\TaskTrigger;
use App\Feed\FeedReader;
use App\Http\GuardedFetcher;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use App\Schedule\Trigger\FeedTrigger;
use App\Schedule\Trigger\TriggerSourceMissingException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FeedTriggerTest extends TestCase
{
    /** @var array<string, list<string>|int> what each feed URL serves: its item titles, or an HTTP status */
    private array $served = [];

    /** @var list<Feed> */
    private array $feeds = [];

    private function trigger(): FeedTrigger
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $served = $this->served[$url] ?? [];
            if (\is_int($served)) {
                return new MockResponse('', ['http_code' => $served]);
            }

            $items = implode('', array_map(static fn (string $title): string => \sprintf('<item><title>%s</title><link>https://example.test/%s</link><guid>%s</guid><description>About %s.</description></item>', $title, rawurlencode($title), $title, $title), $served));

            return new MockResponse('<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><link>https://example.test</link><description>d</description>'.$items.'</channel></rss>', ['response_headers' => ['content-type' => 'application/rss+xml']]);
        });

        $repository = $this->createStub(FeedRepository::class);
        $repository->method('findByOwner')->willReturnCallback(fn (): array => $this->feeds);

        $reader = new FeedReader(new NullLogger(), new GuardedFetcher($client), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock()));

        return new FeedTrigger($repository, $reader, new NullLogger());
    }

    private function feed(int $id, string $label): Feed
    {
        $feed = (new Feed())->setLabel($label)->setUrl('https://1.1.1.'.$id.'/feed.xml');
        (new \ReflectionProperty(Feed::class, 'id'))->setValue($feed, $id);

        return $this->feeds[] = $feed;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function task(array $config = []): ScheduledTask
    {
        return (new ScheduledTask())->setOwner(new User())->setTriggerType(TaskTrigger::FEED)->setTriggerConfig($config);
    }

    private function pass(FeedTrigger $trigger, ScheduledTask $task): ?string
    {
        $poll = $trigger->poll($task, new \DateTimeImmutable());
        $task->setTriggerCursor($poll->cursor);

        return $poll->payload;
    }

    public function testTheFirstPassOnlySetsTheBaseline(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = ['Old one', 'Old two'];
        $task = $this->task();

        self::assertNull($this->pass($this->trigger(), $task));
        self::assertCount(2, $task->getTriggerCursor()['feeds']['f1']);
    }

    public function testNothingNewIsNoOccurrence(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = ['Old one'];
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task);
        $cursor = $task->getTriggerCursor();

        self::assertNull($this->pass($trigger, $task));
        self::assertSame($cursor, $task->getTriggerCursor());
    }

    public function testNewArticlesOfOnePassAreOneOccurrenceAndAreNotSeenTwice(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = ['Old one'];
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task);

        $this->served['https://1.1.1.1/feed.xml'] = ['Fresh A', 'Fresh B', 'Old one'];
        $payload = (string) $this->pass($trigger, $task);

        self::assertStringContainsString('New articles (2)', $payload);
        self::assertStringContainsString('[Blog] Fresh A', $payload);
        self::assertStringContainsString('https://example.test/Fresh%20B', $payload);
        self::assertStringNotContainsString('Old one', $payload);
        self::assertNull($this->pass($trigger, $task));
    }

    public function testKeywordsFilterTheArticlesButTheCursorStillMoves(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = [];
        $task = $this->task(['keywords' => ['symfony', 'PHP']]);
        $trigger = $this->trigger();
        $this->pass($trigger, $task);

        $this->served['https://1.1.1.1/feed.xml'] = ['Gardening tips'];
        self::assertNull($this->pass($trigger, $task));

        $this->served['https://1.1.1.1/feed.xml'] = ['A Symfony release', 'Gardening tips'];
        $payload = (string) $this->pass($trigger, $task);

        self::assertStringContainsString('New articles (1)', $payload);
        self::assertStringContainsString('A Symfony release', $payload);
        self::assertStringNotContainsString('Gardening', $payload);
    }

    public function testAnyFeedWatchesThemAllAndAFeedAddedLaterIsPrimedFirst(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = ['One'];
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task);

        $this->feed(2, 'News');
        $this->served['https://1.1.1.2/feed.xml'] = ['Backlog'];
        $this->served['https://1.1.1.1/feed.xml'] = ['Two', 'One'];
        $payload = (string) $this->pass($trigger, $task);

        self::assertStringContainsString('[Blog] Two', $payload);
        self::assertStringNotContainsString('Backlog', $payload);

        $this->served['https://1.1.1.2/feed.xml'] = ['Breaking', 'Backlog'];
        self::assertStringContainsString('[News] Breaking', (string) $this->pass($trigger, $task));
    }

    public function testOneFeedIsWatchedWhenTheTaskNamesIt(): void
    {
        $this->feed(1, 'Blog');
        $this->feed(2, 'News');
        $this->served = ['https://1.1.1.1/feed.xml' => [], 'https://1.1.1.2/feed.xml' => []];
        $task = $this->task(['feed_id' => 2]);
        $trigger = $this->trigger();
        $this->pass($trigger, $task);

        $this->served = ['https://1.1.1.1/feed.xml' => ['Ignored'], 'https://1.1.1.2/feed.xml' => ['Wanted']];
        $payload = (string) $this->pass($trigger, $task);

        self::assertStringContainsString('Wanted', $payload);
        self::assertStringNotContainsString('Ignored', $payload);
    }

    public function testAFeedThatFailsKeepsItsCursor(): void
    {
        $this->feed(1, 'Blog');
        $this->served['https://1.1.1.1/feed.xml'] = ['One'];
        $task = $this->task();
        $trigger = $this->trigger();
        $this->pass($trigger, $task);
        $cursor = $task->getTriggerCursor();

        $this->served['https://1.1.1.1/feed.xml'] = 503;
        self::assertNull($this->pass($trigger, $task));
        self::assertSame($cursor, $task->getTriggerCursor());

        $this->served['https://1.1.1.1/feed.xml'] = ['Two', 'One'];
        self::assertStringContainsString('Two', (string) $this->pass($trigger, $task));
    }

    public function testADeletedFeedIsReported(): void
    {
        $this->feed(1, 'Blog');

        $this->expectException(TriggerSourceMissingException::class);

        $this->trigger()->poll($this->task(['feed_id' => 9]), new \DateTimeImmutable());
    }
}
