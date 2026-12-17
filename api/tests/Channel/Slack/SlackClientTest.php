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

namespace App\Tests\Channel\Slack;

use App\Channel\ChannelRateLimited;
use App\Channel\Slack\SlackApiException;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SlackClientTest extends SlackTestCase
{
    public function testACallIsMadeAsTheBotAndOnlyTheSocketIsOpenedAsTheApp(): void
    {
        $client = $this->client();

        $client->call('chat.postMessage', ['channel' => 'C1', 'text' => 'Hi']);
        self::assertSame('wss://wss-primary.slack.com/link/?ticket=single-use', $client->socketUrl());

        self::assertSame([['chat.postMessage', ['channel' => 'C1', 'text' => 'Hi'], 'xoxb-bot'], ['apps.connections.open', [], 'xapp-app']], $this->calls);
    }

    public function testARefusalCarriesSlacksErrorCode(): void
    {
        $client = $this->client(static fn (): MockResponse => new MockResponse('{"ok":false,"error":"channel_not_found"}'));

        try {
            $client->call('chat.postMessage');
            self::fail('A refusal is an exception.');
        } catch (SlackApiException $e) {
            self::assertSame('channel_not_found', $e->error);
        }
    }

    public function testBeingRateLimitedSaysForHowLong(): void
    {
        $byHeader = $this->client(static fn (): MockResponse => new MockResponse('{"ok":false,"error":"ratelimited"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '30']]));
        $byError = $this->client(static fn (): MockResponse => new MockResponse('{"ok":false,"error":"ratelimited"}'));

        foreach ([[$byHeader, 30], [$byError, 1]] as [$client, $seconds]) {
            try {
                $client->call('chat.update');
                self::fail('Rate limited.');
            } catch (ChannelRateLimited $e) {
                self::assertSame($seconds, $e->retryAfterSeconds);
            }
        }
    }

    public function testAnAddressThatIsNotASecureWebSocketIsRefused(): void
    {
        $this->expectExceptionMessage('no Socket Mode address');

        $this->client(static fn (): array => ['url' => 'http://example.com'])->socketUrl();
    }
}
