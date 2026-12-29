<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Api;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Agent\Attachment;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Api\Dto\UploadLimits;
use Ada\Cli\Api\SessionClient;
use Ada\Cli\Http\ApiClient;
use Ada\Cli\Http\ApiProblemException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SessionClientTest extends TestCase
{
    public function testAnnounceSessionParsesTheResponse(): void
    {
        $client = $this->client(new MockResponse(json_encode([
            'mercure' => ['hub_url' => 'https://hub.example.org/.well-known/mercure', 'jwt' => 'jwt-1', 'topics' => ['user/1/device/pub-1']],
            'device' => ['public_id' => 'pub-1', 'slug' => 'macbook'],
            'server' => ['min_cli_version' => '1.2.0'],
        ], \JSON_THROW_ON_ERROR)));

        $info = $client->announceSession([], '1.0.0', 'darwin-arm64');

        self::assertSame('jwt-1', $info->mercureJwt);
        self::assertSame(['user/1/device/pub-1'], $info->mercureTopics);
        self::assertSame('macbook', $info->deviceSlug);
        self::assertSame('1.2.0', $info->minCliVersion);
    }

    public function testAnnounceSessionReadsTheSessionIdAndAnOlderServerHasNone(): void
    {
        $body = ['mercure' => ['hub_url' => 'https://h', 'jwt' => 'j', 'topics' => []], 'device' => ['public_id' => 'p', 'slug' => 's'], 'server' => ['min_cli_version' => null]];

        $with = $this->client(new MockResponse(json_encode($body + ['session' => ['id' => 'abc']], \JSON_THROW_ON_ERROR)))->announceSession([], '1.0.0', 'x');
        $without = $this->client(new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR)))->announceSession([], '1.0.0', 'x');

        self::assertSame('abc', $with->sessionId);
        self::assertNull($without->sessionId);
    }

    public function testAMessageWithFilesIsAMultipartFormStreamedFromDisk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ada-attach-');
        \assert(false !== $path);
        file_put_contents($path, "a,b\n1,2");
        $captured = ['headers' => [], 'body' => ''];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $body = $options['body'];
            $captured = ['url' => $url, 'headers' => $options['headers'], 'body' => \is_string($body) ? $body : implode('', iterator_to_array((static function () use ($body) {
                while ('' !== ($chunk = $body(16384))) {
                    yield $chunk;
                }
            })(), false))];

            return new MockResponse(json_encode(['uuid' => 'u', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'j', 'topics' => []]], \JSON_THROW_ON_ERROR), ['http_code' => 201]);
        });

        try {
            (new SessionClient(new ApiClient('https://ada.example.org', 't', $http)))->startConversation('see this', new AgentDefinition('You are a terminal agent.', 'ctx'), 'medium', null, [new Attachment($path, 'data.csv', 'text/csv', 7, false)]);
        } finally {
            unlink($path);
        }

        self::assertSame('https://ada.example.org/api/cli/conversations', $captured['url']);
        self::assertStringContainsString('multipart/form-data; boundary=', implode("\n", $captured['headers']));
        self::assertStringContainsString('name="message"', $captured['body']);
        self::assertStringContainsString('see this', $captured['body']);
        self::assertStringContainsString('name="tier"', $captured['body']);
        self::assertMatchesRegularExpression('/name="attachments\[0\]"; filename="data.csv"/', $captured['body']);
        self::assertStringContainsString("a,b\n1,2", $captured['body']);
    }

    public function testAMessageWithoutFilesStaysJson(): void
    {
        $captured = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options;

            return new MockResponse('', ['http_code' => 202]);
        });

        (new SessionClient(new ApiClient('https://ada.example.org', 't', $http)))->appendMessage('uuid-1', 'hello', null, null, []);

        self::assertStringContainsString('application/json', implode("\n", $captured['headers']));
        self::assertSame('{"message":"hello"}', $captured['body']);
    }

    public function testARefusedFileSurfacesWhatTheServerSaid(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ada-attach-');
        \assert(false !== $path);
        file_put_contents($path, 'x');
        $http = new MockHttpClient(new MockResponse(json_encode([
            'title' => 'Validation Failed',
            'status' => 422,
            'code' => 'validation_failed',
            'violations' => [['propertyPath' => 'attachments', 'title' => 'chart.png: this model cannot read images.']],
        ], \JSON_THROW_ON_ERROR), ['http_code' => 422, 'response_headers' => ['content-type' => 'application/problem+json']]));

        try {
            (new SessionClient(new ApiClient('https://ada.example.org', 't', $http)))->appendMessage('uuid-1', 'look', null, null, [new Attachment($path, 'chart.png', 'image/png', 1, true)]);
            self::fail('the refusal was swallowed');
        } catch (ApiProblemException $e) {
            self::assertSame(422, $e->status);
            self::assertSame('chart.png: this model cannot read images.', $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testMeReadsTheUploadLimitsAndAnOlderServerGetsDefaults(): void
    {
        $limits = MeInfo::fromArray(['server' => ['uploads' => ['max_file_bytes' => 2048, 'max_files' => 2, 'max_total_bytes' => 4096]]])->uploadLimits();
        $older = MeInfo::fromArray(['server' => []])->uploadLimits();

        self::assertEquals(new UploadLimits(2048, 2, 4096), $limits);
        self::assertEquals(UploadLimits::defaults(), $older);
    }

    public function testATierKnowsWhetherItSeesImages(): void
    {
        $base = ['name' => 'fast', 'label' => 'Fast', 'description' => '', 'is_default' => true, 'privacy' => 'private', 'reasoning' => []];

        self::assertTrue(Tier::fromArray($base + ['vision' => true])->vision);
        self::assertFalse(Tier::fromArray($base)->vision);
    }

    public function testCloseSessionPostsToTheCloseRoute(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$seen): MockResponse {
            $seen[] = $method.' '.$url;

            return new MockResponse('', ['http_code' => 204]);
        });

        (new SessionClient(new ApiClient('https://ada.example.org', 't', $http)))->closeSession();

        self::assertSame(['POST https://ada.example.org/api/cli/session/close'], $seen);
    }

    public function testASnapshotKnowsWhenAnotherTerminalHoldsTheTools(): void
    {
        $base = ['uuid' => 'u', 'id' => 1, 'privacy' => 'private', 'messages' => [], 'pending_approvals' => [], 'mercure' => ['jwt' => 'j', 'topics' => []]];

        self::assertTrue(\Ada\Cli\Api\Dto\ConversationSnapshot::fromShowResponse($base + ['open_elsewhere' => true])->openElsewhere);
        self::assertFalse(\Ada\Cli\Api\Dto\ConversationSnapshot::fromShowResponse($base)->openElsewhere);
        // an older server does not say: a terminal conversation is then not shared
        self::assertTrue(\Ada\Cli\Api\Dto\ConversationSnapshot::fromShowResponse($base + ['web_visible' => true])->webVisible);
        self::assertFalse(\Ada\Cli\Api\Dto\ConversationSnapshot::fromShowResponse($base)->webVisible);
    }

    public function testStartConversationSendsTheAgentDefinitionAndOmitsNullFields(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured) {
            $captured = $options['body'];

            return new MockResponse(json_encode([
                'uuid' => 'u-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1', 'user/1/conversation/1/events']],
            ], \JSON_THROW_ON_ERROR));
        });

        $client = new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient));
        $snapshot = $client->startConversation('hello', new AgentDefinition('You are a terminal agent.'));

        self::assertSame('u-1', $snapshot->uuid);
        self::assertSame('private', $snapshot->privacy);
        self::assertFalse($snapshot->isPublic());
        self::assertSame(['user/1/device/pub-1', 'user/1/conversation/1/events'], $snapshot->mercureTopics);

        $decoded = json_decode((string) $captured, true);
        self::assertSame(['message' => 'hello', 'prompt' => 'You are a terminal agent.'], $decoded);
    }

    public function testMeParsesTheAccountAndTheDevice(): void
    {
        $client = $this->client(new MockResponse(json_encode([
            'user' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.org'],
            'device' => ['name' => 'macbook', 'platform' => 'darwin-arm64'],
            'server' => ['min_cli_version' => '99.0.0'],
        ], \JSON_THROW_ON_ERROR)));

        $me = $client->me();

        self::assertSame('Ada Lovelace', $me->userLabel());
        self::assertSame('macbook', $me->deviceName);
        self::assertSame('darwin-arm64', $me->devicePlatform);
        self::assertNotNull($me->minCliVersion);
        self::assertFalse($me->isCliOutdated(), 'a development build is never outdated');
    }

    public function testMeFallsBackToTheEmailThenToAPlaceholder(): void
    {
        $withEmail = $this->client(new MockResponse(json_encode(['user' => ['name' => '', 'email' => 'ada@example.org'], 'device' => [], 'server' => []], \JSON_THROW_ON_ERROR)))->me();
        $bare = $this->client(new MockResponse('{}'))->me();

        self::assertSame('ada@example.org', $withEmail->userLabel());
        self::assertSame('?', $bare->userLabel());
        self::assertFalse($bare->isCliOutdated());
    }

    public function testListConversationsParsesTheSummariesAndSendsTheLimit(): void
    {
        $url = null;
        $httpClient = new MockHttpClient(static function (string $method, string $requested) use (&$url): MockResponse {
            $url = $requested;

            return new MockResponse(json_encode(['conversations' => [
                ['uuid' => 'u-2', 'id' => 2, 'title' => 'Newest', 'title_pending' => false, 'model' => 'fast', 'last_activity_at' => '2026-10-04T10:00:00+00:00', 'created_at' => '2026-10-03T10:00:00+00:00'],
                ['uuid' => 'u-1', 'id' => 1, 'title' => null, 'title_pending' => true, 'model' => null, 'last_activity_at' => null, 'created_at' => null],
            ]], \JSON_THROW_ON_ERROR));
        });

        $summaries = (new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient)))->listConversations(5);

        self::assertStringEndsWith('/api/cli/conversations?limit=5', (string) $url);
        self::assertSame(['u-2', 'u-1'], array_map(static fn ($c) => $c->uuid, $summaries));
        self::assertSame('Newest', $summaries[0]->title);
        self::assertTrue($summaries[1]->titlePending);
        self::assertNull($summaries[1]->lastActivityAt);
    }

    public function testASnapshotKnowsWhetherAReplyIsAwaited(): void
    {
        $show = static fn (array $extra): string => json_encode(['uuid' => 'u-1', 'id' => 1, 'mercure' => ['jwt' => 'j']] + $extra, \JSON_THROW_ON_ERROR);

        self::assertTrue($this->client(new MockResponse($show(['awaiting_reply' => true])))->showConversation('u-1')->awaitingReply);
        self::assertFalse($this->client(new MockResponse($show(['awaiting_reply' => false])))->showConversation('u-1')->awaitingReply);
        // a server that predates the field
        self::assertFalse($this->client(new MockResponse($show([])))->showConversation('u-1')->awaitingReply);
        self::assertTrue($this->client(new MockResponse(json_encode(['uuid' => 'u-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'j']], \JSON_THROW_ON_ERROR)))->startConversation('hi', new AgentDefinition('prompt'))->awaitingReply);
    }

    public function testShowConversationParsesMessagesAndApprovals(): void
    {
        $client = $this->client(new MockResponse(json_encode([
            'uuid' => 'u-1', 'id' => 1, 'title' => 'Chat', 'model' => 'fast', 'reasoning' => null,
            'privacy' => 'public',
            'messages' => [
                ['id' => 1, 'role' => 'user', 'content' => 'hi', 'created_at' => null],
            ],
            'pending_approvals' => [
                ['id' => 7, 'tool_name' => 'fs_write', 'tool_label' => 'Write a file', 'arguments_summary' => 'path=a.txt', 'arguments' => ['path' => 'a.txt']],
            ],
            'mercure' => ['jwt' => 'jwt-3'],
        ], \JSON_THROW_ON_ERROR)));

        $snapshot = $client->showConversation('u-1');

        self::assertTrue($snapshot->isPublic());
        self::assertCount(1, $snapshot->messages);
        self::assertSame('hi', $snapshot->messages[0]->content);
        self::assertCount(1, $snapshot->pendingApprovals);
        self::assertSame('fs_write', $snapshot->pendingApprovals[0]->toolName);
        self::assertSame(['path' => 'a.txt'], $snapshot->pendingApprovals[0]->arguments);
    }

    public function testDecideApprovalPostsTheDecision(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['url' => $url, 'body' => $options['body']];

            return new MockResponse('{"status":"approved"}');
        });

        $client = new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient));
        $client->decideApproval('u-1', 7, approve: true, remember: true);

        self::assertStringContainsString('/api/cli/conversations/u-1/approvals/7', $captured['url']);
        self::assertSame(['decision' => 'approve', 'remember' => true], json_decode((string) $captured['body'], true));
    }

    public function testADenialAsksForTheTurnToBeReRunOnlyWhenToldTo(): void
    {
        $bodies = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies) {
            $bodies[] = json_decode((string) $options['body'], true);

            return new MockResponse('{"status":"denied"}');
        });

        $client = new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient));
        $client->decideApproval('u-1', 7, approve: false, remember: false);
        $client->decideApproval('u-1', 8, approve: false, remember: false, resubmit: true);

        self::assertSame([['decision' => 'deny', 'remember' => false], ['decision' => 'deny', 'remember' => false, 'resubmit' => true]], $bodies);
    }

    public function testTiersMapsEachEntry(): void
    {
        $client = $this->client(new MockResponse(json_encode([
            'tiers' => [
                ['name' => 'fast', 'label' => 'Fast', 'description' => '', 'is_default' => true, 'privacy' => 'public', 'reasoning' => null],
                ['name' => 'private', 'label' => 'Private', 'description' => '', 'is_default' => false, 'privacy' => 'private', 'reasoning' => null],
            ],
        ], \JSON_THROW_ON_ERROR)));

        $tiers = $client->tiers();

        self::assertCount(2, $tiers);
        self::assertTrue($tiers[0]->isPublic());
        self::assertFalse($tiers[1]->isPublic());
    }

    public function testSharingWithTheWebAppPostsTheChoiceAndReadsBackWhatTheServerHolds(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = [$method, $url, $options['body']];

            return new MockResponse('{"web_visible":true}');
        });

        $shared = (new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient)))->setWebVisibility('u-1', true);

        self::assertTrue($shared);
        self::assertSame(['POST', 'https://ada.example.org/api/cli/conversations/u-1/web-visibility', '{"visible":true}'], $captured);
    }

    public function testStartCompactPostsToTheConversationsCompactRoute(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$captured): MockResponse {
            $captured = [$method, $url];

            return new MockResponse('{"folded":4}');
        });

        $call = (new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient)))->startCompact('u-1');

        self::assertSame(['POST', 'https://ada.example.org/api/cli/conversations/u-1/compact'], $captured);
        $result = null;
        for ($i = 0; $i < 10 && null === $result; ++$i) {
            $result = $call->poll();
        }
        self::assertSame(['folded' => 4], $result);
    }

    private function client(MockResponse $response): SessionClient
    {
        return new SessionClient(new ApiClient('https://ada.example.org', 'token', new MockHttpClient([$response])));
    }

    public function testStartConversationSendsTheWorkspaceContextWhenThereIsOne(): void
    {
        $captured = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured) {
            $captured = $options['body'];

            return new MockResponse(json_encode([
                'uuid' => 'u-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });

        (new SessionClient(new ApiClient('https://ada.example.org', 'token', $httpClient)))
            ->startConversation('hello', new AgentDefinition('prompt', '## AGENTS.md', compactPrompt: 'short'), 'fast', 'deep');

        self::assertSame(
            ['message' => 'hello', 'prompt' => 'prompt', 'prompt_compact' => 'short', 'context' => '## AGENTS.md', 'tier' => 'fast', 'reasoning' => 'deep'],
            json_decode((string) $captured, true),
        );
    }
}
