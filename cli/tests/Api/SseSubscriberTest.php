<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Api;

use Ada\Cli\Api\SseSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SseSubscriberTest extends TestCase
{
    public function testPollDecodesAServerSentEvent(): void
    {
        $frames = ['data: '.json_encode(['type' => 'assistant_update', 'content' => 'hi'], \JSON_THROW_ON_ERROR)."\n\n"];
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse($frames, [
            'response_headers' => ['content-type' => 'text/event-stream'],
        ]));

        $subscriber = new SseSubscriber(new EventSourceHttpClient($httpClient));
        $subscriber->subscribe('https://hub.example.org/.well-known/mercure', ['user/1/device/pub-1'], 'jwt-1');

        $event = $subscriber->poll(1.0);

        self::assertNotNull($event);
        self::assertSame('assistant_update', $event['type']);
        self::assertSame('hi', $event['content']);
    }

    public function testPollReturnsNullBeforeSubscribing(): void
    {
        $subscriber = new SseSubscriber(new EventSourceHttpClient(new MockHttpClient()));

        self::assertNull($subscriber->poll());
        self::assertFalse($subscriber->isConnected());
    }

    public function testSubscribeBuildsOneTopicParameterPerTopic(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$captured): MockResponse {
            $captured = $url;

            return new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });

        $subscriber = new SseSubscriber(new EventSourceHttpClient($httpClient));
        $subscriber->subscribe('https://hub.example.org/.well-known/mercure', ['user/1/device/pub-1', 'user/1/conversation/2/events'], 'jwt-1');
        $subscriber->poll(0.5);

        self::assertStringContainsString('match=user%2F1%2Fdevice%2Fpub-1', (string) $captured);
        self::assertStringContainsString('match=user%2F1%2Fconversation%2F2%2Fevents', (string) $captured);
    }

    /**
     * `hub_url` is server-supplied, not user-typed — a hostile or compromised server could
     * otherwise redirect the device to an attacker-controlled hub over plain HTTP and read the
     * subscriber JWT straight off the wire.
     */
    public function testSubscribeRefusesAnInsecureHub(): void
    {
        $subscriber = new SseSubscriber(new EventSourceHttpClient(new MockHttpClient()));

        $this->expectException(\InvalidArgumentException::class);

        $subscriber->subscribe('http://hub.example.org/.well-known/mercure', ['user/1/device/pub-1'], 'jwt-1');
    }

    public function testSubscribeAllowsAnInsecureHubOnLocalhost(): void
    {
        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));
        $subscriber = new SseSubscriber(new EventSourceHttpClient($httpClient));

        $subscriber->subscribe('http://localhost:3000/.well-known/mercure', ['user/1/device/pub-1'], 'jwt-1');

        self::assertTrue($subscriber->isConnected());
    }
}
