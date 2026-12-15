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

namespace App\Tests\Channel\Mattermost;

use App\Channel\ChannelRateLimited;
use App\Channel\ChannelSettingsProvider;
use App\Channel\Mattermost\MattermostClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MattermostClientTest extends MattermostTestCase
{
    public function testEveryCallIsMadeAsTheBotOnTheConfiguredServer(): void
    {
        $client = $this->client();

        self::assertSame(self::BOT, $client->botUserId());
        self::assertSame('GET /users/me', $this->calls()[0]);
        self::assertSame('authorization: Bearer '.self::TOKEN, strtolower(substr($this->requests[0]['auth'], 0, 14)).substr($this->requests[0]['auth'], 14));
        self::assertSame('wss://chat.example.com/api/v4/websocket', $client->websocketUrl());
    }

    public function testAPostIsCreatedInItsThreadAndPatchedInPlace(): void
    {
        $client = $this->client();

        $id = $client->createPost('chan', 'Hello', 'root');
        $client->patchPost($id, 'Hello again');
        $client->patchPost($id, '', ['attachments' => []]);

        self::assertSame(['channel_id' => 'chan', 'message' => 'Hello', 'root_id' => 'root'], $this->requests[0]['body']);
        self::assertSame('PUT /posts/'.$id.'/patch', $this->calls()[1]);
        self::assertSame(['message' => 'Hello again'], $this->requests[1]['body'], 'props are left alone unless given');
        self::assertSame(['message' => '', 'props' => ['attachments' => []]], $this->requests[2]['body']);
    }

    public function testTheMaximumPostSizeIsTheServersOrTheOneEveryServerAccepts(): void
    {
        self::assertSame(20000, $this->client()->maxPostSize());
        self::assertSame(MattermostClient::DEFAULT_MAX_POST_SIZE, $this->client(static fn (): array => ['Other' => 'x'])->maxPostSize());
    }

    public function testAListOfPostsComesBackOldestFirst(): void
    {
        $client = $this->client(static fn (): array => ['order' => ['b', 'a'], 'posts' => [
            'b' => ['id' => 'b', 'create_at' => 20, 'message' => 'second'],
            'a' => ['id' => 'a', 'create_at' => 10, 'message' => 'first'],
        ]]);

        self::assertSame(['first', 'second'], array_column($client->thread('root'), 'message'));
        self::assertSame(['first', 'second'], array_column($client->postsSince('chan', 5), 'message'));
        self::assertSame(['GET /posts/root/thread', 'GET /channels/chan/posts?since=5'], $this->calls());
    }

    public function testADirectChannelIsOpenedBetweenTheBotAndThePerson(): void
    {
        self::assertSame('dmchannel', $this->client()->directChannel(self::BOT, 'user1'));
        self::assertSame([self::BOT, 'user1'], $this->requests[0]['body']);
    }

    public function testAServerAskingToSlowDownSaysForHowLong(): void
    {
        $client = $this->client(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['X-Ratelimit-Reset' => '7']]));

        try {
            $client->createPost('chan', 'Hello');
            self::fail('A 429 is a rate limit.');
        } catch (ChannelRateLimited $e) {
            self::assertSame(7, $e->retryAfterSeconds);
        }
    }

    // what was sent may be quoted in an error body: only the server's error id is repeated
    public function testAnErrorNamesItsKindAndNeverRepeatsTheBodyOrAnId(): void
    {
        $client = $this->client(static fn (): MockResponse => new MockResponse('{"id":"api.post.create_post.root_id.app_error","message":"secret text of the post"}', ['http_code' => 400]));

        try {
            $client->patchPost('abcdefghijklmnopqrstuvwxyz', 'secret text of the post');
            self::fail('A 400 is an error.');
        } catch (\RuntimeException $e) {
            self::assertSame('Mattermost answered 400 (api.post.create_post.root_id.app_error) to PUT /posts/{id}/patch.', $e->getMessage());
        }
    }

    public function testAnUnconfiguredOrMalformedServerIsRefusedBeforeAnyCall(): void
    {
        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturn(null);
        $http = new MockHttpClient(static fn () => self::fail('No call may be made.'));

        try {
            new MattermostClient($http, $settings)->botUserId();
            self::fail('Not set up.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not set up', $e->getMessage());
        }

        $this->expectExceptionMessage('"channels.mattermost.base_url" must be an http(s) URL');
        $this->client(options: ['base_url' => 'ftp://chat.example.com'])->botUserId();
    }
}
