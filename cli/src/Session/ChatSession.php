<?php

declare(strict_types=1);

namespace Ada\Cli\Session;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Agent\Attachment;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\SessionInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Api\SessionClient;
use Ada\Cli\Api\SseSubscriber;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Http\PendingCall;
use Ada\Cli\Http\SessionRevokedException;
use Ada\Cli\Http\UpgradeRequiredException;
use Ada\Cli\Mcp\ConversationHandle;
use Ada\Cli\Mcp\LocalToolServer;
use Ada\Cli\Mcp\PendingPlan;
use Ada\Cli\Mcp\PendingQuestion;
use Ada\Cli\Mcp\TodoList;
use Ada\Cli\Mcp\ToolCallObserver;
use Ada\Cli\Mcp\ToolRegistry;
use Ada\Cli\Policy\ApprovalLedger;
use Ada\Cli\Support\Clock;
use Ada\Cli\Support\SystemClock;
use Ada\Cli\Tool\Shell\BackgroundTasks;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Ties the whole runtime loop together — announce the
 * tool schema, subscribe to the Mercure topics the server hands back, open or resume a
 * conversation, and on every tick drain at most one SSE event: a JSON-RPC device tool call is
 * answered locally (through LocalToolServer, itself gated by the same LocalPolicy every other
 * entry point goes through) and posted back to `/api/cli/rpc`; anything else (an
 * App\Mercure\ConversationEventPublisher event) is handed untouched to the registered listener —
 * Ada\Cli\Tui\ChatScreen is that listener, but this class has no idea a TUI exists, which is what
 * keeps it usable from `ada -p` too.
 *
 * A lost connection is never silent: when the stream drops the session says so, tries again with a
 * growing delay and says when it is back; a turn that goes quiet is reported too. These are *local*
 * events — `cli.connection_lost`, `cli.reconnecting` (attempt, delay), `cli.reconnected`,
 * `cli.turn_stalled` — handed to the same listener as the server's, under a `cli.` prefix no
 * App\Mercure\ConversationEventPublisher type ever has. Other transport failures (an API call that
 * cannot reach the server) still propagate out of pump() to the caller.
 */
final class ChatSession implements ChatSessionInterface
{
    private const int RPC_RESPONSE_ATTEMPTS = 4;
    private const int RPC_RESPONSE_RETRY_MICROSECONDS = 500_000;
    private const int REMEMBERED_CALLS = 200;

    /** @var array<string, true> the ids of the calls already run, newest first */
    private array $handledCalls = [];

    private ?ConversationSnapshot $conversation = null;
    private ?string $hubUrl = null;
    private float $lastHeartbeatAt = 0.0;
    private bool $closed = false;
    private int $pendingApprovals = 0;
    private ?PendingCall $compacting = null;
    private bool $sharedWithWeb = false;

    // the topics/jwt the last successful subscribe() call used — kept purely so pump() can
    // re-subscribe after a clean stream close, since SseSubscriber::subscribe() takes no "reuse
    // the last one" shorthand of its own
    /** @var list<string> */
    private array $lastTopics = [];
    private string $lastJwt = '';

    /** @var (callable(array<string, mixed>): void)|null */
    private $eventListener;

    public function __construct(
        private readonly SessionClient $sessionClient,
        private readonly SseSubscriber $subscriber,
        private readonly LocalToolServer $localToolServer,
        private readonly ConversationHandle $conversationHandle,
        private readonly ApprovalLedger $approvalLedger,
        private readonly ToolRegistry $registry,
        private readonly string $cliVersion,
        private readonly string $platform,
        /** @var \Closure(): AgentDefinition read when a conversation starts, so a long session sees an edited AGENTS.md */
        private readonly \Closure $agent,
        private readonly float $heartbeatIntervalSeconds = 20.0,
        private readonly ToolCallObserver $toolCallObserver = new ToolCallObserver(),
        private readonly ConnectionMonitor $monitor = new ConnectionMonitor(),
        private readonly Clock $clock = new SystemClock(),
        private readonly PendingQuestion $pendingQuestion = new PendingQuestion(),
        private readonly ?BackgroundTasks $backgroundTasks = null,
        private readonly TodoList $todoList = new TodoList(),
        private readonly PendingPlan $pendingPlan = new PendingPlan(),
        /** @var (\Closure(int): void)|null waits that many microseconds; a test passes its own */
        private readonly ?\Closure $sleep = null,
        // a hash of the folder this process works in: the path itself never leaves the machine
        private readonly ?string $workspaceKey = null,
    ) {
    }

    /**
     * @param callable(array<string, mixed>): void $listener
     */
    public function onEvent(callable $listener): void
    {
        $this->eventListener = $listener;
    }

    /**
     * @param callable(\Ada\Cli\Mcp\ToolCallReport): void $listener
     */
    public function onToolCall(callable $listener): void
    {
        $this->toolCallObserver->setListener($listener);
    }

    public function announce(): SessionInfo
    {
        $info = $this->sessionClient->announceSession($this->registry->toAnnouncement(), $this->cliVersion, $this->platform);
        $this->hubUrl = $info->mercureHubUrl;
        $this->subscribe($info->mercureTopics, $info->mercureJwt);
        $this->lastHeartbeatAt = $this->clock->now();

        return $info;
    }

    /**
     * @return list<Tier>
     */
    public function tiers(): array
    {
        return $this->sessionClient->tiers();
    }

    /**
     * @param list<Attachment> $attachments
     */
    public function startConversation(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): ConversationSnapshot
    {
        $conversation = $this->attach($this->announcingAgainIfUnknown(fn (): ConversationSnapshot => $this->sessionClient->startConversation($message, ($this->agent)(), $tier, $reasoning, $attachments, $this->workspaceKey)));
        $this->monitor->turnStarted($this->clock->now());

        return $conversation;
    }

    public function resumeConversation(string $uuid): ConversationSnapshot
    {
        return $this->attach($this->announcingAgainIfUnknown(fn (): ConversationSnapshot => $this->sessionClient->showConversation($uuid)));
    }

    /**
     * @return list<ConversationSummary>
     */
    public function recentConversations(int $limit = 20): array
    {
        return $this->sessionClient->listConversations($limit);
    }

    public function workspaceKey(): ?string
    {
        return $this->workspaceKey;
    }

    // of this folder: another project's conversation carries that project's instructions and git state
    public function resumeLatestConversation(): ?ConversationSnapshot
    {
        $latest = $this->sessionClient->listConversations(1, $this->workspaceKey)[0] ?? null;

        return null === $latest ? null : $this->resumeConversation($latest->uuid);
    }

    public function me(): MeInfo
    {
        return $this->sessionClient->me();
    }

    /**
     * Reads the open conversation again — what the stream may have missed — and re-subscribes with
     * the fresh token and topics the server hands back.
     */
    public function refreshConversation(): ConversationSnapshot
    {
        $uuid = $this->requireConversation()->uuid;

        return $this->attach($this->announcingAgainIfUnknown(fn (): ConversationSnapshot => $this->sessionClient->showConversation($uuid)));
    }

    public function currentConversation(): ?ConversationSnapshot
    {
        return $this->conversation;
    }

    /**
     * @param list<Attachment> $attachments
     */
    public function sendMessage(string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): void
    {
        $conversation = $this->requireConversation();
        $this->announcingAgainIfUnknown(fn () => $this->sessionClient->appendMessage($conversation->uuid, $message, $tier, $reasoning, $attachments));
        $this->monitor->turnStarted($this->clock->now());
    }

    public function stopStreaming(): void
    {
        $this->sessionClient->stopConversation($this->requireConversation()->uuid);
    }

    public function shareWithWeb(bool $visible): bool
    {
        return $this->sharedWithWeb = $this->sessionClient->setWebVisibility($this->requireConversation()->uuid, $visible);
    }

    public function isSharedWithWeb(): bool
    {
        return $this->sharedWithWeb;
    }

    public function compact(): void
    {
        if (null !== $this->compacting) {
            throw new \LogicException('A compaction is already running.');
        }

        $this->compacting = $this->sessionClient->startCompact($this->requireConversation()->uuid);
    }

    /**
     * Revokes this device's session server-side (`DELETE /api/cli/session`) — Tui\ChatScreen's
     * `/logout`. Best-effort from the
     * caller's point of view: the local credentials are the real thing to clear either way.
     */
    public function endSession(): void
    {
        $this->sessionClient->endSession();
    }

    /**
     * @param array<string, mixed> $arguments the exact arguments shown on the approval card — must
     *                                        match, key for key, what the server replays in its
     *                                        next `tools/call`, or ApprovalLedger will refuse it
     */
    public function decideApproval(int $approvalId, string $toolName, array $arguments, bool $approve, bool $remember, bool $resubmit = false): void
    {
        $conversation = $this->requireConversation();

        // recorded locally *before* the server is told: ChatSession has no way to guarantee which
        // of the two happens first over the wire otherwise, and the local ledger is the one that
        // must never be caught missing an entry the server is about to replay.
        if ($approve) {
            $this->approvalLedger->record($conversation->uuid, $toolName, $arguments, $remember);
        }

        $this->announcingAgainIfUnknown(fn () => $this->sessionClient->decideApproval($conversation->uuid, $approvalId, $approve, $remember, $resubmit));

        // the turn picks up again from here: the quiet while a human decided is not a stall
        $this->pendingApprovals = max(0, $this->pendingApprovals - 1);
        $this->monitor->noteEvent($this->clock->now());
    }

    /**
     * One non-blocking pump step, meant to be called from a `Tui::onTick()` hook (or a plain loop
     * for `ada -p`). Sends a heartbeat when due, retries a dropped stream when its turn has come,
     * and drains at most one pending SSE event.
     */
    public function pump(): void
    {
        $now = $this->clock->now();

        $this->backgroundTasks?->poll();
        $this->heartbeatIfDue($now);
        $this->reconnectIfDropped($now);

        try {
            $event = $this->subscriber->poll();
        } catch (ExceptionInterface) {
            // the stream broke under us (a transport error, a hub that did not speak SSE): handled
            // like a stream that ended
            $this->subscriber->close();
            $event = null;
        }

        $this->watchConnection($now);

        if (null !== $event) {
            $this->monitor->noteEvent($now);
            $this->dispatch($event);
        }

        if (0 === $this->pendingApprovals && $this->monitor->shouldWarnStall($now)) {
            $this->emitLocal(['type' => 'cli.turn_stalled', 'seconds' => (int) $this->monitor->stallSeconds()]);
        }

        $this->pollCompaction();

        // asked by a tool call
        $questions = $this->pendingQuestion->takeFresh();
        if (null !== $questions) {
            $this->emitLocal(['type' => 'cli.question', 'questions' => $questions]);
        }

        // proposed by a plan_propose call
        $plan = $this->pendingPlan->takeFresh();
        if (null !== $plan) {
            $this->emitLocal(['type' => 'cli.plan', 'plan' => $plan]);
        }

        // a todo_write call; another conversation's list is never shown
        $todos = $this->todoList->takeFresh();
        if (null !== $todos && $todos['conversation'] === $this->conversationHandle->uuid()) {
            $this->emitLocal(['type' => 'cli.todo', 'tasks' => $todos['tasks']]);
        }
    }

    public function pendingPlan(): ?string
    {
        return $this->pendingPlan->plan($this->conversationHandle->uuid());
    }

    public function dismissPlan(): void
    {
        $this->pendingPlan->clear();
    }

    public function todos(): array
    {
        return $this->todoList->tasks($this->conversationHandle->uuid());
    }

    public function pendingQuestion(): ?array
    {
        return $this->pendingQuestion->questions($this->conversationHandle->uuid());
    }

    public function dismissQuestion(): void
    {
        $this->pendingQuestion->clear();
    }

    public function close(): void
    {
        $alreadyClosed = $this->closed;
        $this->closed = true;
        $this->backgroundTasks?->killAll();
        // an answer nobody will read must not throw when it is dropped
        $this->compacting?->cancel();
        $this->compacting = null;
        $this->subscriber->close();

        // the server stops offering this process's tools at once; never worth failing an exit over
        if (!$alreadyClosed) {
            try {
                $this->sessionClient->closeSession();
            } catch (\Throwable) {
            }
        }
    }

    private function pollCompaction(): void
    {
        if (null === $this->compacting) {
            return;
        }

        try {
            $result = $this->compacting->poll();
        } catch (SessionRevokedException|UpgradeRequiredException $e) {
            $this->compacting = null;

            throw $e;
        } catch (\Throwable $e) {
            $this->compacting = null;
            $this->emitLocal(['type' => 'cli.compact_failed', 'message' => $e instanceof ApiProblemException ? $e->getMessage() : 'the server could not be reached ('.$e->getMessage().')']);

            return;
        }

        if (null !== $result) {
            $this->compacting = null;
            $this->emitLocal(['type' => 'cli.compacted', 'folded' => (int) ($result['folded'] ?? 0)]);
        }
    }

    private function attach(ConversationSnapshot $conversation): ConversationSnapshot
    {
        if (null === $this->hubUrl) {
            throw new \LogicException('announce() must be called before opening a conversation.');
        }

        $this->conversation = $conversation;
        $this->sharedWithWeb = $conversation->webVisible;
        $this->conversationHandle->set($conversation->uuid, $conversation->isPublic());
        $this->subscribe($conversation->mercureTopics, $conversation->mercureJwt);

        return $conversation;
    }

    /**
     * @param list<string> $topics
     */
    private function subscribe(array $topics, string $jwt): void
    {
        \assert(null !== $this->hubUrl);

        $this->subscriber->subscribe($this->hubUrl, $topics, $jwt);
        $this->lastTopics = $topics;
        $this->lastJwt = $jwt;
    }

    /**
     * Tells the listener when the stream drops and when it is back. A stream that ended — or broke —
     * under us is a drop; a drop ends when the hub answers the new subscription.
     */
    private function watchConnection(float $now): void
    {
        if ($this->closed || [] === $this->lastTopics) {
            return;
        }

        if (!$this->subscriber->isConnected() && !$this->monitor->isDropped()) {
            if ($this->monitor->noteDrop($now)) {
                $this->emitLocal(['type' => 'cli.connection_lost']);
            }

            return;
        }

        if ($this->monitor->isDropped() && $this->subscriber->isEstablished()) {
            $this->monitor->noteReconnected($now);
            $this->emitLocal(['type' => 'cli.reconnected']);
            $this->recoverMissedCalls();
        }
    }

    /**
     * A call published while the stream was down never arrived: without this the worker waits out
     * its whole patience and the model is told the device did not answer. Never fatal: the stream is
     * back, and a call that cannot be recovered times out as it did before.
     */
    private function recoverMissedCalls(): void
    {
        try {
            $calls = $this->sessionClient->pendingRpcCalls();
        } catch (\Throwable) {
            return;
        }

        foreach ($calls as $call) {
            $this->handleRpcMessage($call);
        }
    }

    /**
     * Re-subscribes with the topics and token the last subscribe() used, each attempt further from
     * the previous one (ConnectionMonitor's backoff) so a hub that stays down is not hammered. Also
     * covers a subscription the hub never answered: EventSourceHttpClient keeps such a request
     * "connected" while it retries by itself.
     */
    private function reconnectIfDropped(float $now): void
    {
        if ($this->closed || null === $this->hubUrl || !$this->monitor->shouldAttemptReconnect($now) || $this->subscriber->isEstablished()) {
            return;
        }

        $this->monitor->noteReconnectAttempt($now);
        $this->emitLocal(['type' => 'cli.reconnecting', 'attempt' => $this->monitor->attempts(), 'delay' => $this->monitor->nextDelay()]);
        $this->subscribe($this->lastTopics, $this->lastJwt);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function dispatch(array $event): void
    {
        if (isset($event['jsonrpc'])) {
            $this->handleRpcMessage($event);

            return;
        }

        match ($event['type'] ?? null) {
            'turn_complete', 'error' => $this->monitor->turnEnded(),
            'approval_request' => ++$this->pendingApprovals,
            'approval_removed' => $this->pendingApprovals = max(0, $this->pendingApprovals - 1),
            default => null,
        };

        $this->emitLocal($event);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function emitLocal(array $event): void
    {
        if (null !== $this->eventListener) {
            ($this->eventListener)($event);
        }
    }

    private function requireConversation(): ConversationSnapshot
    {
        return $this->conversation ?? throw new \LogicException('No conversation is open yet.');
    }

    /**
     * @param array<string, mixed> $event
     */
    private function handleRpcMessage(array $event): void
    {
        // the same call can come twice: on the stream, and again when the missed ones are asked for
        $id = \is_scalar($event['id'] ?? null) ? (string) $event['id'] : null;
        if (null !== $id) {
            if (isset($this->handledCalls[$id])) {
                return;
            }
            $this->handledCalls = [$id => true] + \array_slice($this->handledCalls, 0, self::REMEMBERED_CALLS - 1, true);
        }

        $response = $this->localToolServer->handle(json_encode($event, \JSON_THROW_ON_ERROR));
        if (null === $response) {
            return;
        }

        $decoded = json_decode($response, true);
        if (!\is_array($decoded)) {
            return;
        }

        try {
            $this->postRpcResponse($decoded);
        } catch (ApiProblemException) {
            // the server no longer waits for this answer (unknown or already answered), nothing to redo
        } finally {
            // the call may have run for a long while with nobody polling: that is not a quiet turn
            $this->monitor->noteEvent($this->clock->now());
        }
    }

    /**
     * An answer the server was too busy to take (a burst of calls past its rate limit) is offered
     * again: dropped, the call would cost the model its whole timeout for a result that exists.
     *
     * @param array<string, mixed> $response
     */
    private function postRpcResponse(array $response): void
    {
        $shortened = false;
        for ($attempt = 1;; ++$attempt) {
            try {
                $this->sessionClient->postRpcResponse($response);

                return;
            } catch (ApiProblemException $e) {
                // refused for its size: said in its place, or the model waits out its timeout for nothing. Once: a
                // server that refuses the short sentence too would be asked for ever
                if (413 === $e->status && isset($response['result']) && !$shortened) {
                    $shortened = true;
                    $response = ['jsonrpc' => '2.0', 'id' => $response['id'] ?? null, 'result' => [
                        'content' => [['type' => 'text', 'text' => 'The result was too large to send back. Ask for less: a narrower path or pattern, fewer lines, a smaller range.']],
                        'isError' => true,
                    ]];

                    continue;
                }

                if (429 !== $e->status || $attempt >= self::RPC_RESPONSE_ATTEMPTS) {
                    throw $e;
                }
            } catch (TransportExceptionInterface $e) {
                if ($attempt >= self::RPC_RESPONSE_ATTEMPTS) {
                    return;
                }
            }

            ($this->sleep ?? usleep(...))(self::RPC_RESPONSE_RETRY_MICROSECONDS * $attempt);
        }
    }

    /**
     * The server forgot this process (a session purged after a day's silence): announce the tools again
     * and replay the call once. The mercure topics are the same strings, so the open stream stays valid.
     * The server refuses before touching anything, which is what makes the replay safe.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private function announcingAgainIfUnknown(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (ApiProblemException $e) {
            if (!self::isUnknownSession($e)) {
                throw $e;
            }
        }

        $this->reannounce();

        return $call();
    }

    private function reannounce(): void
    {
        $this->sessionClient->announceSession($this->registry->toAnnouncement(), $this->cliVersion, $this->platform);
    }

    private static function isUnknownSession(ApiProblemException $e): bool
    {
        return 409 === $e->status && 'unknown_session' === $e->problemCode;
    }

    /**
     * The heartbeat, from inside a tool call that keeps pump() from running. Never throws: a command
     * must not fail because the server could not be told this process is alive.
     */
    public function keepAlive(): void
    {
        try {
            $this->heartbeatIfDue($this->clock->now());
        } catch (\Throwable) {
        }
    }

    private function heartbeatIfDue(float $now): void
    {
        if ($now - $this->lastHeartbeatAt >= $this->heartbeatIntervalSeconds) {
            $this->lastHeartbeatAt = $now;

            try {
                $this->sessionClient->heartbeat();
            } catch (ApiProblemException $e) {
                // purged after a long sleep: register again so the tools come back (a 429 just waits)
                if (self::isUnknownSession($e)) {
                    $this->reannounce();
                }
            } catch (SessionRevokedException|UpgradeRequiredException $e) {
                throw $e;
            } catch (TransportExceptionInterface|\RuntimeException) {
                // rate limited, unreachable or restarting (a 5xx): the next interval retries, a missed beat
                // only delays the online mark — and an unreachable server shows up as a dropped stream anyway
            }
        }
    }
}
