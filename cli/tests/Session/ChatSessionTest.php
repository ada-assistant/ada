<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Session;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Api\SessionClient;
use Ada\Cli\Api\SseSubscriber;
use Ada\Cli\Http\ApiClient;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\LocalToolServer;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Mcp\ToolCallHandler;
use Ada\Cli\Mcp\ToolCallObserver;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Policy\AuditLog;
use Ada\Cli\Policy\CommandPolicy;
use Ada\Cli\Policy\LocalPolicy;
use Ada\Cli\Session\ChatSession;
use Ada\Cli\Session\ConnectionMonitor;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Tests\Mcp\FakeTool;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tool\AskUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ChatSessionTest extends TestCase
{
    private string $auditPath;

    protected function setUp(): void
    {
        $this->auditPath = sys_get_temp_dir().'/ada-cli-audit-'.bin2hex(random_bytes(4)).'.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->auditPath);
    }

    public function testResumeLatestConversationOpensTheFirstOfTheDevicesConversations(): void
    {
        $requested = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                str_contains($url, '/api/cli/conversations?') => new MockResponse(json_encode(['conversations' => [
                    ['uuid' => 'newest', 'id' => 2, 'title' => 'T', 'title_pending' => false, 'model' => null, 'last_activity_at' => null, 'created_at' => null],
                ]], \JSON_THROW_ON_ERROR)),
                default => new MockResponse(json_encode([
                    'uuid' => 'newest', 'id' => 2, 'privacy' => 'private', 'messages' => [], 'pending_approvals' => [],
                    'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/conversation/2/events']],
                ], \JSON_THROW_ON_ERROR)),
            };
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, []);
        $session->announce();
        $conversation = $session->resumeLatestConversation();

        self::assertSame('newest', $conversation?->uuid);
        self::assertSame('newest', $session->currentConversation()?->uuid);
        self::assertStringEndsWith('/api/cli/conversations?limit=1', $requested[1]);
        self::assertStringEndsWith('/api/cli/conversations/newest', $requested[2]);
    }

    public function testAConversationIsStartedAndContinuedWithinItsFolder(): void
    {
        $requests = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, (string) ($options['body'] ?? '')];

            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                str_contains($url, '/api/cli/conversations?') => new MockResponse('{"conversations":[]}'),
                default => new MockResponse(json_encode([
                    'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'model' => 'fast', 'reasoning' => 'low',
                    'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/conversation/1/events']],
                ], \JSON_THROW_ON_ERROR)),
            };
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));
        $key = hash('sha256', '/work/here');

        $session = $this->session($apiClient, $sseClient, [], workspaceKey: $key);
        $session->announce();
        $started = $session->startConversation('hello');
        $latest = $session->resumeLatestConversation();

        self::assertStringContainsString('"workspace":"'.$key.'"', $requests[1][1]);
        self::assertSame(['fast', 'low'], [$started->model, $started->reasoning]);
        self::assertStringEndsWith('/api/cli/conversations?limit=1&workspace='.$key, $requests[2][0]);
        self::assertNull($latest);
    }

    public function testResumeLatestConversationIsNullWhenTheDeviceHasNone(): void
    {
        $apiClient = new MockHttpClient(static fn (string $method, string $url): MockResponse => str_ends_with($url, '/api/cli/session')
            ? new MockResponse(self::sessionAnnounceResponse())
            : new MockResponse('{"conversations":[]}'));
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, []);
        $session->announce();

        self::assertNull($session->resumeLatestConversation());
        self::assertNull($session->currentConversation());
    }

    public function testPumpAnswersADeviceToolCallAndPostsTheResponseBack(): void
    {
        $apiCalls = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$apiCalls): MockResponse {
            $apiCalls[] = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? null];

            if (str_ends_with($url, '/api/cli/conversations')) {
                return new MockResponse(json_encode([
                    'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                    'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1', 'user/1/conversation/1/events']],
                ], \JSON_THROW_ON_ERROR));
            }

            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse('{}');
        });

        $rpcRequest = ['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'tools/call', 'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']]];
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode($rpcRequest, \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));

        $session = $this->session($apiClient, $sseClient, [new FakeTool('fs_read', readOnly: true)]);
        $session->announce();
        $session->startConversation('hello');

        $session->pump();

        $rpcCall = array_values(array_filter($apiCalls, static fn (array $call): bool => str_ends_with($call['url'], '/api/cli/rpc')));
        self::assertNotEmpty($rpcCall, 'Expected a POST to /api/cli/rpc.');

        $decoded = json_decode((string) $rpcCall[0]['body'], true);
        self::assertSame('r-1', $decoded['id']);
        self::assertFalse($decoded['result']['isError']);
    }

    public function testPumpAnnouncesTheQuestionsAnAskUserCallLeftBehind(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });
        $rpcRequest = ['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'tools/call', 'params' => ['name' => 'ask_user', 'arguments' => ['questions' => [['question' => 'Which one?', 'options' => ['A', 'B']]]]]];
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode($rpcRequest, \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));

        $pending = new PendingQuestion();
        $handle = new ConversationHandle();
        $session = $this->session($apiClient, $sseClient, [new AskUser($pending, $handle)], pending: $pending, conversationHandle: $handle);
        $events = [];
        $session->onEvent(static function (array $event) use (&$events): void {
            $events[] = $event;
        });
        $session->announce();
        $session->startConversation('hello');

        $session->pump();
        $session->pump();

        $questions = [['question' => 'Which one?', 'options' => ['A', 'B'], 'allow_other' => true]];
        self::assertSame([['type' => 'cli.question', 'questions' => $questions]], array_values(array_filter($events, static fn (array $e): bool => 'cli.question' === $e['type'])), 'announced once, not on every pump');
        self::assertSame($questions, $session->pendingQuestion());

        $session->dismissQuestion();
        self::assertNull($session->pendingQuestion());
    }

    public function testPumpAnnouncesTheTaskListOnceAndOnlyForTheOpenConversation(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return str_ends_with($url, '/api/cli/session')
                ? new MockResponse(self::sessionAnnounceResponse())
                : new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR));
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $list = new TodoList();
        $handle = new ConversationHandle();
        $session = $this->session($apiClient, $sseClient, [], conversationHandle: $handle, todoList: $list);
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        $session->startConversation('hello');

        $tasks = [['content' => 'Fix it', 'status' => 'in_progress']];
        $list->replace('conv-1', $tasks);
        $session->pump();
        $session->pump();
        $list->replace('another', [['content' => 'Elsewhere', 'status' => 'pending']]);
        $session->pump();

        $todo = array_values(array_filter($events, static fn (array $e): bool => 'cli.todo' === $e['type']));
        self::assertSame([['type' => 'cli.todo', 'tasks' => $tasks]], $todo);
        self::assertSame($tasks, $session->todos());
    }

    public function testPumpAnnouncesAProposedPlanOnce(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return str_ends_with($url, '/api/cli/session')
                ? new MockResponse(self::sessionAnnounceResponse())
                : new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR));
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $plan = new PendingPlan();
        $session = $this->session($apiClient, $sseClient, [], pendingPlan: $plan);
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        $session->startConversation('hello');

        $plan->propose('conv-1', '# Plan');
        $session->pump();
        $session->pump();

        $announced = array_values(array_filter($events, static fn (array $e): bool => 'cli.plan' === $e['type']));
        self::assertSame([['type' => 'cli.plan', 'plan' => '# Plan']], $announced);
        self::assertSame('# Plan', $session->pendingPlan());

        $session->dismissPlan();
        self::assertNull($session->pendingPlan());
    }

    public function testOnToolCallIsNotifiedWhenAnRpcCallIsAnswered(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });
        $rpcRequest = ['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'tools/call', 'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']]];
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode($rpcRequest, \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));

        $reports = [];
        $session = $this->session($apiClient, $sseClient, [new FakeTool('fs_read', readOnly: true)]);
        $session->onToolCall(static function (\Ada\Cli\Mcp\ToolCallReport $report) use (&$reports): void {
            $reports[] = $report;
        });
        $session->announce();
        $session->startConversation('hello');

        $session->pump();

        self::assertSame(['Started', 'Finished'], array_map(static fn ($r) => $r->phase->name, $reports));
        self::assertSame('fs_read', $reports[0]->toolName);
        self::assertSame('a.txt', $reports[0]->target);
    }

    public function testAToolAnswerTheServerWasTooBusyToTakeIsOfferedAgain(): void
    {
        $posts = 0;
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$posts): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }
            if (str_contains($url, '/rpc')) {
                return ++$posts < 3
                    ? new MockResponse('{"status":429,"detail":"Too Many Requests","code":"too_many_requests"}', ['http_code' => 429, 'response_headers' => ['Content-Type' => 'application/problem+json']])
                    : new MockResponse('{}');
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });
        $rpcRequest = ['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'tools/call', 'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']]];
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode($rpcRequest, \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));
        $waits = [];

        $session = $this->session($apiClient, $sseClient, [new FakeTool('fs_read', readOnly: true)], sleep: static function (int $microseconds) use (&$waits): void {
            $waits[] = $microseconds;
        });
        $session->announce();
        $session->startConversation('hello');
        $session->pump();

        self::assertSame(3, $posts);
        self::assertSame([500_000, 1_000_000], $waits);
    }

    public function testAToolAnswerTooLargeForTheServerIsSaidInItsPlace(): void
    {
        $bodies = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }
            if (str_contains($url, '/rpc')) {
                $bodies[] = json_decode((string) $options['body'], true);

                return 1 === \count($bodies)
                    ? new MockResponse('{"status":413,"detail":"Too large","code":"payload_too_large"}', ['http_code' => 413, 'response_headers' => ['Content-Type' => 'application/problem+json']])
                    : new MockResponse('{}');
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });
        $rpcRequest = ['jsonrpc' => '2.0', 'id' => 'r-1', 'method' => 'tools/call', 'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']]];
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode($rpcRequest, \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));

        $session = $this->session($apiClient, $sseClient, [new FakeTool('fs_read', readOnly: true)]);
        $session->announce();
        $session->startConversation('hello');
        $session->pump();

        self::assertCount(2, $bodies);
        self::assertSame('r-1', $bodies[1]['id']);
        self::assertTrue($bodies[1]['result']['isError']);
        self::assertStringContainsString('too large', $bodies[1]['result']['content'][0]['text']);
    }

    public function testAServerThatRestartsDoesNotBreakTheHeartbeat(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return str_ends_with($url, '/api/cli/session')
                ? new MockResponse(self::sessionAnnounceResponse())
                : new MockResponse('Bad Gateway', ['http_code' => 502]);
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, [], heartbeatIntervalSeconds: 0.0);
        $session->announce();

        $session->pump();

        $this->expectNotToPerformAssertions();
    }

    public function testPumpDispatchesAConversationEventToTheListener(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']],
            ], \JSON_THROW_ON_ERROR));
        });

        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            ['data: '.json_encode(['type' => 'turn_complete'], \JSON_THROW_ON_ERROR)."\n\n"],
            ['response_headers' => ['content-type' => 'text/event-stream']],
        ));

        $session = $this->session($apiClient, $sseClient, []);
        $session->announce();
        $session->startConversation('hello');

        $received = null;
        $session->onEvent(static function (array $event) use (&$received): void {
            $received = $event;
        });

        $session->pump();

        self::assertSame(['type' => 'turn_complete'], $received);
    }

    public function testPumpSendsAHeartbeatWhenDue(): void
    {
        $heartbeatSent = false;
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$heartbeatSent): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            if (str_ends_with($url, '/api/cli/heartbeat')) {
                $heartbeatSent = true;
            }

            return new MockResponse('{}');
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, [], heartbeatIntervalSeconds: 0.0);
        $session->announce();

        $session->pump();

        self::assertTrue($heartbeatSent);
    }

    public function testARateLimitedHeartbeatDoesNotBreakThePump(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse('{"status":429,"detail":"Too Many Requests","code":"too_many_requests"}', [
                'http_code' => 429,
                'response_headers' => ['Content-Type' => 'application/problem+json'],
            ]);
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, [], heartbeatIntervalSeconds: 0.0);
        $session->announce();

        $session->pump();

        $this->expectNotToPerformAssertions();
    }

    public function testAStreamThatClosesIsReportedOnceThenRetriedWithGrowingDelays(): void
    {
        $clock = new FrozenClock(1000.0);
        $connects = 0;
        $session = $this->sessionWithStreams($connects, [], $clock);
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        self::assertSame(1, $connects);

        $session->pump();
        self::assertSame(['cli.connection_lost'], $this->types($events));

        $clock->advance(0.5);
        $session->pump();
        self::assertSame(1, $connects, 'not before the first delay');

        $clock->advance(0.5);
        $session->pump();
        self::assertSame(2, $connects);

        $clock->advance(1.9);
        $session->pump();
        self::assertSame(2, $connects, 'the second delay is longer');

        $clock->advance(0.1);
        $session->pump();
        self::assertSame(3, $connects);

        self::assertSame(['cli.connection_lost', 'cli.reconnecting', 'cli.reconnecting'], $this->types($events));
        self::assertSame(1, $events[1]['attempt']);
        self::assertSame(2.0, $events[1]['delay']);
        self::assertSame(2, $events[2]['attempt']);
        self::assertSame(4.0, $events[2]['delay']);
    }

    public function testTheFirstEventAfterADropIsPrecededByReconnected(): void
    {
        $clock = new FrozenClock(1000.0);
        $connects = 0;
        $alive = new MockResponse(['data: {"type":"assistant_update","content":"hi"}'."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]);
        $session = $this->sessionWithStreams($connects, [new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]), $alive], $clock);
        $events = [];
        $this->collect($session, $events);
        $session->announce();

        $session->pump();
        $clock->advance(1.0);
        $session->pump();

        self::assertSame(['cli.connection_lost', 'cli.reconnecting', 'cli.reconnected', 'assistant_update'], $this->types($events));
    }

    public function testACallMissedWhileTheStreamWasDownIsRunOnceItIsBack(): void
    {
        $clock = new FrozenClock(1000.0);
        $call = ['jsonrpc' => '2.0', 'id' => 'missed-1', 'method' => 'tools/call', 'params' => ['name' => 'fs_read', 'arguments' => ['path' => 'a.txt']]];
        $answers = [];
        $asked = 0;
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($call, &$answers, &$asked): MockResponse {
            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                str_ends_with($url, '/api/cli/rpc/pending') => new MockResponse(json_encode(['calls' => 1 === ++$asked ? [$call] : []], \JSON_THROW_ON_ERROR)),
                str_ends_with($url, '/api/cli/rpc') => (static function () use ($options, &$answers): MockResponse {
                    $answers[] = json_decode((string) $options['body'], true, flags: \JSON_THROW_ON_ERROR)['id'];

                    return new MockResponse('{}');
                })(),
                default => new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR)),
            };
        });
        // the stream of the conversation ends, comes back, and then delivers the very call that was already recovered
        $streams = [
            new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]),
            new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]),
            new MockResponse(['data: {"type":"typing"}'."\n\n", 'data: '.json_encode($call, \JSON_THROW_ON_ERROR)."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]),
        ];
        $sseClient = new MockHttpClient(static function () use (&$streams): MockResponse {
            return array_shift($streams) ?? new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $session = $this->session($apiClient, $sseClient, [new FakeTool('fs_read', readOnly: true)], monitor: new ConnectionMonitor(), clock: $clock);
        $session->announce();
        $session->startConversation('hello');

        $session->pump();
        $clock->advance(1.0);
        $session->pump();
        $session->pump();
        $session->pump();

        self::assertSame(1, $asked);
        self::assertSame(['missed-1'], $answers);
    }

    public function testAServerWithoutTheRecoveryEndpointChangesNothing(): void
    {
        $clock = new FrozenClock(1000.0);
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                str_ends_with($url, '/api/cli/rpc/pending') => new MockResponse('{"status":404,"code":"not_found","detail":"Not Found"}', ['http_code' => 404, 'response_headers' => ['Content-Type' => 'application/problem+json']]),
                default => new MockResponse('{}'),
            };
        });
        $streams = [
            new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]),
            new MockResponse(['data: {"type":"typing"}'."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]),
        ];
        $sseClient = new MockHttpClient(static function () use (&$streams): MockResponse {
            return array_shift($streams) ?? new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $session = $this->session($apiClient, $sseClient, [], monitor: new ConnectionMonitor(), clock: $clock);
        $events = [];
        $this->collect($session, $events);
        $session->announce();

        $session->pump();
        $clock->advance(1.0);
        $session->pump();

        self::assertContains('cli.reconnected', $this->types($events));
    }

    public function testAnEventThatArrivesOnAHealthyStreamIsNotAReconnection(): void
    {
        $connects = 0;
        $alive = new MockResponse(['data: {"type":"assistant_update"}'."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]);
        $session = $this->sessionWithStreams($connects, [$alive], new FrozenClock(1000.0));
        $events = [];
        $this->collect($session, $events);
        $session->announce();

        $session->pump();

        self::assertSame(['assistant_update'], $this->types($events));
    }

    public function testClosingTheSessionEndsTheRetries(): void
    {
        $clock = new FrozenClock(1000.0);
        $connects = 0;
        $session = $this->sessionWithStreams($connects, [], $clock);
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        $session->pump();

        $session->close();
        $clock->advance(60.0);
        $session->pump();

        self::assertSame(1, $connects);
        self::assertSame(['cli.connection_lost'], $this->types($events));
    }

    public function testATurnThatGoesQuietIsReportedOnceAndNeverWhileAnApprovalWaits(): void
    {
        $clock = new FrozenClock(1000.0);
        $connects = 0;
        $approval = new MockResponse(['data: {"type":"approval_request","id":7}'."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]);
        // the first stream belongs to announce(); startConversation() subscribes again
        $session = $this->sessionWithStreams($connects, [$this->silentStream(), $approval], $clock, new ConnectionMonitor(stallSeconds: 90.0));
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        $session->startConversation('hello');
        $clock->advance(10.0);

        $session->pump();
        $clock->advance(200.0);
        $session->pump();
        self::assertNotContains('cli.turn_stalled', $this->types($events), 'a human is deciding: not a stall');

        $session->decideApproval(7, 'fs_write', [], approve: false, remember: false);
        $clock->advance(89.0);
        $session->pump();
        self::assertNotContains('cli.turn_stalled', $this->types($events));

        $clock->advance(2.0);
        $session->pump();
        $clock->advance(500.0);
        $session->pump();
        self::assertSame(1, array_count_values($this->types($events))['cli.turn_stalled']);
    }

    public function testATurnThatEndsCanNoLongerStall(): void
    {
        $clock = new FrozenClock(1000.0);
        $connects = 0;
        $done = new MockResponse(['data: {"type":"turn_complete"}'."\n\n"], ['response_headers' => ['content-type' => 'text/event-stream']]);
        $session = $this->sessionWithStreams($connects, [$this->silentStream(), $done], $clock, new ConnectionMonitor(stallSeconds: 90.0));
        $events = [];
        $this->collect($session, $events);
        $session->announce();
        $session->startConversation('hello');

        $session->pump();
        $clock->advance(1000.0);
        $session->pump();

        self::assertNotContains('cli.turn_stalled', $this->types($events));
    }

    public function testRefreshConversationReadsItAgainAndResubscribesWithTheNewToken(): void
    {
        $clock = new FrozenClock(1000.0);
        $subscriptions = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                'POST' === $method => new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-start', 'topics' => ['t/start']]], \JSON_THROW_ON_ERROR)),
                default => new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'awaiting_reply' => true, 'messages' => [['id' => 1, 'role' => 'user', 'content' => 'hello', 'created_at' => null]], 'pending_approvals' => [], 'mercure' => ['jwt' => 'jwt-fresh', 'topics' => ['t/fresh']]], \JSON_THROW_ON_ERROR)),
            };
        });
        $sseClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$subscriptions): MockResponse {
            $subscriptions[] = [$url, $options['normalized_headers']['authorization'][0] ?? ''];

            return new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $session = new ChatSession(
            new SessionClient(new ApiClient('https://ada.example.org', 'token', $apiClient)),
            new SseSubscriber(new EventSourceHttpClient($sseClient)),
            new LocalToolServer($registry = new ToolRegistry([]), new ToolCallHandler($registry, new LocalPolicy(new ApprovalLedger(), new CommandPolicy()), new AuditLog($this->auditPath), $handle = new ConversationHandle())),
            $handle,
            new ApprovalLedger(),
            $registry,
            '1.0.0',
            'darwin-arm64',
            static fn (): AgentDefinition => new AgentDefinition('You are a terminal agent.'),
            clock: $clock,
        );
        $session->announce();
        $session->startConversation('hello');

        $snapshot = $session->refreshConversation();

        self::assertTrue($snapshot->awaitingReply);
        self::assertSame('hello', $snapshot->messages[0]->content);
        self::assertSame($snapshot, $session->currentConversation());
        self::assertStringContainsString('match='.rawurlencode('t/fresh'), $subscriptions[array_key_last($subscriptions)][0]);
        self::assertStringContainsString('jwt-fresh', $subscriptions[array_key_last($subscriptions)][1]);
    }

    public function testDecideApprovalRecordsLocallyBeforeNotifyingTheServer(): void
    {
        $apiCalls = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$apiCalls): MockResponse {
            $apiCalls[] = ['url' => $url, 'body' => $options['body'] ?? null];

            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }

            return new MockResponse(json_encode([
                'uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private',
                'mercure' => ['jwt' => 'jwt-2', 'topics' => []],
            ], \JSON_THROW_ON_ERROR));
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $ledger = new ApprovalLedger();
        $session = $this->session($apiClient, $sseClient, [], ledger: $ledger);
        $session->announce();
        $session->startConversation('hello');

        $session->decideApproval(7, 'fs_write', ['path' => 'a.txt'], approve: true, remember: false);

        self::assertTrue($ledger->consume('conv-1', 'fs_write', ['path' => 'a.txt']));

        $decisionCall = array_values(array_filter($apiCalls, static fn (array $call): bool => str_contains($call['url'], '/approvals/7')));
        self::assertNotEmpty($decisionCall);
        self::assertSame(['decision' => 'approve', 'remember' => false], json_decode((string) $decisionCall[0]['body'], true));
    }

    private static function unknownSession(): MockResponse
    {
        return new MockResponse('{"status":409,"detail":"unknown","code":"unknown_session"}', [
            'http_code' => 409,
            'response_headers' => ['Content-Type' => 'application/problem+json'],
        ]);
    }

    public function testAHeartbeatTheServerDoesNotKnowAnnouncesTheToolsAgain(): void
    {
        $announces = 0;
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$announces): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                ++$announces;

                return new MockResponse(self::sessionAnnounceResponse());
            }

            return self::unknownSession();
        });
        $sseClient = new MockHttpClient(fn (): MockResponse => $this->silentStream());

        $session = $this->session($apiClient, $sseClient, [], heartbeatIntervalSeconds: 0.0);
        $session->announce();
        $session->pump();

        self::assertSame(2, $announces);
    }

    public function testAMessageTheServerRefusesAsUnknownSessionIsReplayedAfterAnnouncingAgain(): void
    {
        $announces = 0;
        $appends = 0;
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$announces, &$appends): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                ++$announces;

                return new MockResponse(self::sessionAnnounceResponse());
            }
            if (str_ends_with($url, '/messages')) {
                return 1 === ++$appends ? self::unknownSession() : new MockResponse('', ['http_code' => 202]);
            }

            return new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR));
        });
        $sseClient = new MockHttpClient(fn (): MockResponse => $this->silentStream());

        $session = $this->session($apiClient, $sseClient, []);
        $session->announce();
        $session->startConversation('hello');
        $session->sendMessage('again');

        self::assertSame(2, $appends);
        self::assertSame(2, $announces);
    }

    public function testAnotherConflictIsNotTreatedAsAnUnknownSession(): void
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/api/cli/session')) {
                return new MockResponse(self::sessionAnnounceResponse());
            }
            if (str_ends_with($url, '/messages')) {
                return new MockResponse('{"status":409,"detail":"x","code":"something_else"}', ['http_code' => 409, 'response_headers' => ['Content-Type' => 'application/problem+json']]);
            }

            return new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR));
        });
        $session = $this->session($apiClient, new MockHttpClient(fn (): MockResponse => $this->silentStream()), []);
        $session->announce();
        $session->startConversation('hello');

        $this->expectException(\Ada\Cli\Http\ApiProblemException::class);
        $session->sendMessage('again');
    }

    public function testClosingTellsTheServerOnceAndAFailureNeverSurfaces(): void
    {
        $closes = 0;
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$closes): MockResponse {
            if (str_ends_with($url, '/session/close')) {
                ++$closes;

                throw new \Symfony\Component\HttpClient\Exception\TransportException('down');
            }

            return new MockResponse(self::sessionAnnounceResponse());
        });
        $session = $this->session($apiClient, new MockHttpClient(fn (): MockResponse => $this->silentStream()), []);
        $session->announce();

        $session->close();
        $session->close();

        self::assertSame(1, $closes);
    }

    public function testEndSessionDeletesTheSessionServerSide(): void
    {
        $apiCalls = [];
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$apiCalls): MockResponse {
            $apiCalls[] = ['method' => $method, 'url' => $url];

            return new MockResponse('');
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, []);
        $session->endSession();

        self::assertSame(['method' => 'DELETE', 'url' => 'https://ada.example.org/api/cli/session'], $apiCalls[0]);
    }

    private function silentStream(): MockResponse
    {
        return new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
    }

    public function testACompactionAnswersThroughPumpWithoutBlocking(): void
    {
        $session = $this->sessionCompacting([new MockResponse(['', '{"folded":', '6}'], ['response_headers' => ['content-type' => 'application/json']])]);
        $events = [];
        $this->collect($session, $events);

        $session->compact();
        for ($i = 0; $i < 10 && !\in_array('cli.compacted', $this->types($events), true); ++$i) {
            $session->pump();
        }

        $compacted = array_values(array_filter($events, static fn (array $e): bool => 'cli.compacted' === $e['type']));
        self::assertSame([['type' => 'cli.compacted', 'folded' => 6]], $compacted);

        $session->pump();
        self::assertCount(1, array_filter($this->types($events), static fn (string $t): bool => 'cli.compacted' === $t), 'said once');
    }

    public function testACompactionTheServerRefusesIsReportedNotThrown(): void
    {
        $refusal = static fn (): MockResponse => new MockResponse('{"code":"turn_in_progress","detail":"A turn is running: wait for the answer before compacting."}', ['http_code' => 409, 'response_headers' => ['content-type' => 'application/problem+json']]);
        $session = $this->sessionCompacting([$refusal(), $refusal()]);
        $events = [];
        $this->collect($session, $events);

        $session->compact();
        for ($i = 0; $i < 10 && !\in_array('cli.compact_failed', $this->types($events), true); ++$i) {
            $session->pump();
        }

        $failed = array_values(array_filter($events, static fn (array $e): bool => 'cli.compact_failed' === $e['type']));
        self::assertSame('A turn is running: wait for the answer before compacting.', $failed[0]['message']);

        // the slot is free again
        $session->compact();
        $session->close();
    }

    public function testARevokedSessionDuringACompactionPropagates(): void
    {
        $session = $this->sessionCompacting([new MockResponse('', ['http_code' => 401])]);
        $session->compact();

        $this->expectException(SessionRevokedException::class);
        for ($i = 0; $i < 10; ++$i) {
            $session->pump();
        }
    }

    public function testASecondCompactionWhileOneRunsIsRefused(): void
    {
        $session = $this->sessionCompacting([new MockResponse('{"folded":1}')]);
        $session->compact();

        try {
            $session->compact();
            self::fail('A second compaction was accepted.');
        } catch (\LogicException) {
            $session->close();
            $this->addToAssertionCount(1);
        }
    }

    /**
     * A session whose stream is built from $responses, then empty streams that close at once; counts
     * every connection made to the hub.
     *
     * @param list<MockResponse> $responses
     */
    private function sessionWithStreams(int &$connects, array $responses, FrozenClock $clock, ?ConnectionMonitor $monitor = null): ChatSession
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            return str_ends_with($url, '/api/cli/session')
                ? new MockResponse(self::sessionAnnounceResponse())
                : new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR));
        });
        $sseClient = new MockHttpClient(static function () use (&$connects, &$responses): MockResponse {
            ++$connects;

            return array_shift($responses) ?? new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });

        return $this->session($apiClient, $sseClient, [], monitor: $monitor ?? new ConnectionMonitor(), clock: $clock);
    }

    /**
     * @param list<MockResponse> $compactResponses
     */
    private function sessionCompacting(array $compactResponses): ChatSession
    {
        $apiClient = new MockHttpClient(static function (string $method, string $url) use (&$compactResponses): MockResponse {
            return match (true) {
                str_ends_with($url, '/api/cli/session') => new MockResponse(self::sessionAnnounceResponse()),
                str_ends_with($url, '/compact') => array_shift($compactResponses) ?? throw new \LogicException('Compacted more often than scripted.'),
                default => new MockResponse(json_encode(['uuid' => 'conv-1', 'id' => 1, 'privacy' => 'private', 'mercure' => ['jwt' => 'jwt-2', 'topics' => ['user/1/device/pub-1']]], \JSON_THROW_ON_ERROR)),
            };
        });
        $sseClient = new MockHttpClient(static fn (): MockResponse => new MockResponse([], ['response_headers' => ['content-type' => 'text/event-stream']]));

        $session = $this->session($apiClient, $sseClient, []);
        $session->announce();
        $session->startConversation('hello');

        return $session;
    }

    /**
     * @param list<array<string, mixed>> $events filled as the session emits
     */
    private function collect(ChatSession $session, array &$events): void
    {
        $session->onEvent(static function (array $event) use (&$events): void {
            $events[] = $event;
        });
    }

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return list<string>
     */
    private function types(array $events): array
    {
        return array_map(static fn (array $event): string => (string) $event['type'], $events);
    }

    private static function sessionAnnounceResponse(): string
    {
        return json_encode([
            'mercure' => ['hub_url' => 'https://hub.example.org/.well-known/mercure', 'jwt' => 'jwt-1', 'topics' => ['user/1/device/pub-1']],
            'device' => ['public_id' => 'pub-1', 'slug' => 'macbook'],
            'server' => ['min_cli_version' => null],
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<\Ada\Cli\Tool\LocalToolInterface> $tools
     */
    private function session(MockHttpClient $apiHttpClient, MockHttpClient $sseHttpClient, array $tools, ?ApprovalLedger $ledger = null, float $heartbeatIntervalSeconds = 20.0, ?ConnectionMonitor $monitor = null, ?Clock $clock = null, ?PendingQuestion $pending = null, ?ConversationHandle $conversationHandle = null, ?TodoList $todoList = null, ?PendingPlan $pendingPlan = null, ?\Closure $sleep = null, ?string $workspaceKey = null): ChatSession
    {
        $conversationHandle ??= new ConversationHandle();
        $registry = new ToolRegistry($tools);
        $ledger ??= new ApprovalLedger();
        $observer = new ToolCallObserver();

        $handler = new ToolCallHandler(
            $registry,
            new LocalPolicy($ledger, new CommandPolicy()),
            new AuditLog($this->auditPath),
            $conversationHandle,
            $observer,
        );

        return new ChatSession(
            new SessionClient(new ApiClient('https://ada.example.org', 'token', $apiHttpClient)),
            new SseSubscriber(new EventSourceHttpClient($sseHttpClient)),
            new LocalToolServer($registry, $handler),
            $conversationHandle,
            $ledger,
            $registry,
            '1.0.0',
            'darwin-arm64',
            static fn (): AgentDefinition => new AgentDefinition('You are a terminal agent.'),
            heartbeatIntervalSeconds: $heartbeatIntervalSeconds,
            toolCallObserver: $observer,
            monitor: $monitor ?? new ConnectionMonitor(),
            clock: $clock ?? new SystemClock(),
            pendingQuestion: $pending ?? new PendingQuestion(),
            todoList: $todoList ?? new TodoList(),
            pendingPlan: $pendingPlan ?? new PendingPlan(),
            sleep: $sleep ?? static function (int $microseconds): void {},
            workspaceKey: $workspaceKey,
        );
    }
}
