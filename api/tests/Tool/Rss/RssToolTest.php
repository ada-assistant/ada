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

namespace App\Tests\Tool\Rss;

use App\Ai\Citation\CitationRegistry;
use App\Ai\ConversationContext;
use App\Ai\Streaming\TurnStepCollector;
use App\Entity\Conversation;
use App\Entity\Feed;
use App\Entity\User;
use App\Feed\FeedReader;
use App\Http\GuardedFetcher;
use App\Integration\SourceSyncRecorder;
use App\Repository\CalendarRepository;
use App\Repository\FeedRepository;
use App\Repository\McpConnectorRepository;
use App\Tool\Rss\RssTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class RssToolTest extends TestCase
{
    private function makeTool(): RssTool
    {
        // An empty ConversationContext has no owner → requireOwner() throws
        // "no user context", which lets us exercise argument validation without
        // performing any real HTTP request. FeedReader is final (cannot be
        // stubbed) but is never reached in these validation paths, so a real
        // instance with stubbed transport is enough.
        return new RssTool(
            new ConversationContext(),
            $this->createStub(FeedRepository::class),
            new FeedReader(new NullLogger(), new GuardedFetcher($this->createStub(HttpClientInterface::class)), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock())),
            new CitationRegistry(),
            new TurnStepCollector(new MockClock()),
        );
    }

    public function testToolHasSingleReadOnlyAction(): void
    {
        $reflection = new \ReflectionClass(RssTool::class);
        $attributes = $reflection->getAttributes(AsTool::class);

        $this->assertCount(1, $attributes);

        $names = array_map(static fn ($a) => $a->newInstance()->name, $attributes);
        $this->assertSame(['rss_list_entries'], $names);
    }

    public function testEntriesAreNumberedForCitationOnceCutToTheLimit(): void
    {
        $rss = static fn (string $slug, string $date): string => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title><link>https://example.test</link><description>d</description>'
            .'<item><title>'.$slug.'</title><link>https://example.test/'.$slug.'</link><pubDate>'.$date.'</pubDate></item></channel></rss>';
        $headers = ['response_headers' => ['content-type' => 'application/rss+xml']];
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));
        $repository = $this->createStub(FeedRepository::class);
        $repository->method('findByOwner')->willReturn([
            (new Feed())->setLabel('One')->setUrl('https://1.1.1.1/one.xml'),
            (new Feed())->setLabel('Two')->setUrl('https://1.1.1.1/two.xml'),
        ]);
        $client = new MockHttpClient([
            new MockResponse($rss('old', 'Wed, 01 Jul 2026 08:00:00 +0000'), $headers),
            new MockResponse($rss('new', 'Thu, 02 Jul 2026 08:00:00 +0000'), $headers),
        ]);
        $tool = new RssTool($context, $repository, new FeedReader(new NullLogger(), new GuardedFetcher($client), new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock())), new CitationRegistry(), new TurnStepCollector(new MockClock()));

        $data = json_decode($tool->listEntries(limit: 1), true);

        self::assertSame('https://example.test/new', $data['entries'][0]['link']);
        self::assertSame('[1]', $data['entries'][0]['ref']);
        self::assertCount(2, $tool->getSourceCollection());
    }

    public function testTheSubscribedLabelsComeFirstWhateverFeedWasAskedFor(): void
    {
        $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title><item><title>a</title><link>https://example.test/a</link></item></channel></rss>';
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));
        $repository = $this->createStub(FeedRepository::class);
        $repository->method('findByOwner')->willReturn([
            (new Feed())->setLabel('One')->setUrl('https://1.1.1.1/one.xml'),
            (new Feed())->setLabel('Two')->setUrl('https://1.1.1.1/two.xml'),
        ]);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($rss));
        $recorder = new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock());
        $tool = new RssTool($context, $repository, new FeedReader(new NullLogger(), new GuardedFetcher($client), $recorder), new CitationRegistry(), new TurnStepCollector(new MockClock()));

        $json = $tool->listEntries(feed: 'two');
        $data = json_decode($json, true);

        self::assertSame(['One', 'Two'], $data['feeds']);
        self::assertSame(['feeds', 'since', 'entries', 'total'], array_keys($data), 'the labels must lead the payload: a cap cuts it from the end');
        self::assertCount(1, $data['entries']);
    }

    public function testTheFeedsReadAreAttachedToTheOpenStep(): void
    {
        $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title><item><title>a</title><link>https://example.test/a</link></item></channel></rss>';
        $context = new ConversationContext();
        $context->set((new Conversation())->setOwner(new User()));
        $feeds = [];
        foreach ([['One', 3], ['Two', 8]] as [$label, $id]) {
            $feed = (new Feed())->setLabel($label)->setUrl('https://1.1.1.1/'.$label.'.xml');
            (new \ReflectionProperty(Feed::class, 'id'))->setValue($feed, $id);
            $feeds[] = $feed;
        }
        $repository = $this->createStub(FeedRepository::class);
        $repository->method('findByOwner')->willReturn($feeds);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($rss));
        $recorder = new SourceSyncRecorder($this->createStub(CalendarRepository::class), $this->createStub(FeedRepository::class), $this->createStub(McpConnectorRepository::class), new MockClock());
        $steps = new TurnStepCollector(new MockClock());
        $tool = new RssTool($context, $repository, new FeedReader(new NullLogger(), new GuardedFetcher($client), $recorder), new CitationRegistry(), $steps);

        $steps->begin(1, 1, 's');
        $steps->open('rss_list_entries', null);
        $tool->listEntries();

        self::assertSame([['type' => 'feed', 'id' => 3], ['type' => 'feed', 'id' => 8]], $steps->steps()[0]['sources']);
    }

    public function testInvalidSinceFormatThrowsInvalidArgumentException(): void
    {
        $tool = $this->makeTool();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid date format');

        $tool->listEntries(since: 'not-a-date');
    }

    public function testValidSinceIsAcceptedBeforeFeedLookup(): void
    {
        $tool = $this->makeTool();

        // "", "today", "yesterday" and a valid YYYY-MM-DD must pass the since parsing; the only
        // failure allowed here is the missing user/feed context (RuntimeException).
        foreach (['', 'today', 'yesterday', '2026-07-01'] as $since) {
            try {
                $tool->listEntries(since: $since);
                $this->fail('Expected a RuntimeException due to missing feed context.');
            } catch (\InvalidArgumentException $e) {
                $this->fail(\sprintf('Should not throw InvalidArgumentException for "%s": %s', $since, $e->getMessage()));
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('context', $e->getMessage());
            }
        }
    }
}
