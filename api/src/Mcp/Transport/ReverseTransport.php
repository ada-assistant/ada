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

namespace App\Mcp\Transport;

use App\Ai\Streaming\ChatCancellation;
use App\Ai\Subagent\SubagentScope;
use App\Entity\DeviceSession;
use App\Entity\UserDevice;
use App\Messenger\ChatTurnLock;
use App\Repository\DeviceRpcCallRepository;
use Mcp\Client\Exception\ConnectionException;
use Mcp\Client\Transport\BaseTransport;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Psr\Log\LoggerInterface;

/**
 * The CLI device's half of an Mcp\Client connection: Mercure downstream (send()), an HTTP polling
 * mailbox upstream (App\Entity\DeviceRpcCall, since the worker blocked in a tool call and the php
 * container answering `POST /api/cli/rpc` are different processes — see
 * App\Repository\DeviceRpcCallRepository). Everything else — Mcp\Client\Protocol,
 * Mcp\Client\State\ClientState, CallToolResult decoding — is the vendor SDK, unmodified; this class
 * only ever needs to answer "is there a response for this request id yet", the same question
 * Mcp\Client\Transport\HttpTransport asks of its SSE stream.
 *
 * connect() is NOT a no-op: verified against the SDK (Mcp\Client\Protocol::connect()/initialize()),
 * the default (handshake-era) protocol revision always sends a real `initialize` request and waits
 * for the device's answer, exactly like a `tools/call`: that round-trip is
 * accepted rather than special-cased away.
 *
 * @phpstan-import-type McpFiber from TransportInterface
 */
final class ReverseTransport extends BaseTransport
{
    // set once, on the first run() this instance ever makes, and never touched again — a fixed
    // point in time rather than a counter decremented once per poll iteration. The counter it
    // replaced (turnBudgetRemaining -= pollIntervalSeconds, once per loop) assumed each iteration
    // took exactly pollIntervalSeconds, which understates real elapsed time by however long
    // pollResponses()'s own DB round-trip takes — on a slow connection that drift compounds across
    // however many iterations the wait runs for. Wall-clock time cannot drift.
    private ?float $deadline = null;

    // the SDK numbers its requests from 1 on every connection, so two workers serving the same
    // device would collide in the mailbox: a request leaves under a random id and the answer is
    // given back its own id before the SDK sees it. Keyed by the SDK's id (as a string).
    /** @var array<string, string> */
    private array $externalIds = [];

    // what the SDK said when it last suspended: the request it waits for and, for a call given its
    // own timeout (App\Mcp\McpConnection::call()), the moment it gives up
    private mixed $awaiting = null;

    // when this worker last wrote that it still waits for a call, by SDK id
    /** @var array<string, int> */
    private array $saidWaitingAt = [];

    public function __construct(
        private readonly UserDevice $device,
        private readonly DeviceRpcCallRepository $rpcCalls,
        private readonly DeviceRpcPublisher $publisher,
        private readonly ChatCancellation $cancellation,
        private readonly int $conversationId,
        // App\Config\AdaConfig's advanced.device.turn_budget — App\Mcp\McpConnectionPool caches
        // one connection per source per request/turn, so a single ReverseTransport legitimately
        // serves several tool calls, and the budget is meant to span all of them: deadline() below
        // only ever computes its fixed point once, on the very first call.
        private readonly float $turnBudgetRemaining,
        private readonly float $pollIntervalSeconds = 0.15,
        // the process serving this conversation and the conversation's uuid: a tools/call says whom it is for,
        // so the CLI can refuse one that is not (the topic alone is routing, not authority)
        private readonly ?DeviceSession $session = null,
        private readonly ?string $conversationUuid = null,
        // a call can wait minutes on a human's machine: the turn's lock has to stay alive meanwhile
        private readonly ?ChatTurnLock $turnLock = null,
        // the connection is shared with the turn that delegated: the scope says, per call, who is asking
        private readonly ?SubagentScope $subagentScope = null,
        ?LoggerInterface $logger = null,
        // how long a call without a timeout of its own is waited for: told to the CLI, which fits its hooks and
        // the tools of its own MCP servers inside it instead of answering a call the worker gave up on
        private readonly ?int $callTimeout = null,
    ) {
        parent::__construct($logger);
    }

    public function connect(): void
    {
        $result = $this->run(new \Fiber(fn () => $this->handleInitialize()));

        if ($result instanceof Error) {
            $this->warn('The device failed the MCP handshake.', ['reason' => $result->message]);

            throw new ConnectionException('Initialization failed: '.$result->message);
        }
    }

    public function send(string $data): void
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($data, true, flags: \JSON_THROW_ON_ERROR);
        $changed = false;

        if (null !== $this->session && 'tools/call' === ($decoded['method'] ?? null)) {
            $meta = \is_array($decoded['params']['_meta'] ?? null) ? $decoded['params']['_meta'] : [];
            $meta['ada/session'] = (string) $this->session->getPublicId();
            if (null !== $this->conversationUuid) {
                $meta['ada/conversation'] = $this->conversationUuid;
            }
            $decoded['params']['_meta'] = $meta;
            $changed = true;
        }

        if (true === $this->subagentScope?->isActive() && 'tools/call' === ($decoded['method'] ?? null)) {
            $meta = \is_array($decoded['params']['_meta'] ?? null) ? $decoded['params']['_meta'] : [];
            $meta['ada/subagent'] = true;
            $decoded['params']['_meta'] = $meta;
            $changed = true;
        }

        if (null !== $this->callTimeout && 'tools/call' === ($decoded['method'] ?? null)) {
            $meta = \is_array($decoded['params']['_meta'] ?? null) ? $decoded['params']['_meta'] : [];
            $meta['ada/timeout'] = $this->callTimeout;
            $decoded['params']['_meta'] = $meta;
            $changed = true;
        }

        // a notification (e.g. notifications/initialized) carries no id and expects no answer —
        // only a request needs a mailbox row to poll
        $externalId = null;
        if (isset($decoded['id'])) {
            $externalId = bin2hex(random_bytes(16));
            $this->externalIds[(string) $decoded['id']] = $externalId;
            $decoded['id'] = $externalId;
            $changed = true;
        }

        if ($changed) {
            $data = json_encode($decoded, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        }

        if (null !== $externalId) {
            $this->rpcCalls->create($this->device, $externalId, $decoded);
        }

        $this->publisher->publish($this->device, $data, $this->session);
    }

    /**
     * @param McpFiber $fiber
     *
     * @return Response<array<string, mixed>>|Error
     */
    public function runRequest(\Fiber $fiber, ?callable $onProgress = null): Response|Error
    {
        return $this->run($fiber);
    }

    public function close(): void
    {
        $this->handleClose('Transport closed');
    }

    /**
     * @param McpFiber $fiber
     *
     * @return Response<array<string, mixed>>|Error
     */
    private function run(\Fiber $fiber): Response|Error
    {
        $deadline = $this->deadline ??= microtime(true) + max(0.0, $this->turnBudgetRemaining);

        if (!$fiber->isStarted()) {
            $this->awaiting = $fiber->start();
        }

        while (!$fiber->isTerminated()) {
            $this->tick($fiber, $deadline);
            $this->turnLock?->refresh();

            if ($fiber->isTerminated()) {
                break;
            }

            if (microtime(true) >= $deadline) {
                // tick() itself only resumes the fiber with an in-band error when there is an
                // actual pending request to attach it to. This is the backstop for the one state
                // that cannot reach that branch — the fiber suspended with no request registered
                // yet ($this->state still null, or an empty pending list) — so the wait cannot
                // simply spin past the budget until the SDK's own (much larger) request timeout.
                // App\Mcp\McpConnection::guard()/connect() already unwrap Mcp\Exception\ConnectionException
                // the same way as every other transport failure.
                $this->warn('The device tool budget was exhausted with no request in flight.');

                throw new ConnectionException('The device tool budget for this turn has been exhausted.');
            }

            $this->pause();
        }

        return $fiber->getReturn();
    }

    /**
     * Between two looks at the mailbox. A sub-task running beside others gives them the hand meanwhile
     * (App\Ai\Toolbox\DelegationInterleavingExecutor resumes it), and still only looks again once the
     * interval has passed: the mailbox is a table.
     */
    private function pause(): void
    {
        if (null === $this->subagentScope?->slot()) {
            usleep((int) ($this->pollIntervalSeconds * 1_000_000));

            return;
        }

        $until = microtime(true) + $this->pollIntervalSeconds;
        do {
            \Fiber::suspend();
        } while (microtime(true) < $until);
    }

    /**
     * @param McpFiber $fiber
     */
    private function tick(\Fiber $fiber, float $deadline): void
    {
        $this->pollResponses();

        if (!$fiber->isSuspended() || null === $this->state) {
            return;
        }

        foreach ($this->state->getPendingRequests() as $pending) {
            $requestId = $pending['request_id'];

            $response = $this->state->consumeResponse($requestId);
            if (null !== $response) {
                $this->awaiting = $fiber->resume($response);

                return;
            }

            if ($this->cancellation->isRequested($this->conversationId)) {
                $this->logger->info('A device tool call was cancelled by the user.', $this->callContext($requestId, $pending['timestamp']));
                $this->abandon($requestId);
                $this->awaiting = $fiber->resume(Error::forInternalError('Cancelled by the user.', $requestId));

                return;
            }

            if (microtime(true) >= $deadline) {
                $this->warn('The device tool budget for this turn was exhausted while a call was waiting.', $this->callContext($requestId, $pending['timestamp']));
                $this->abandon($requestId);
                $this->awaiting = $fiber->resume(Error::forInternalError('The device tool budget for this turn has been exhausted.', $requestId));

                return;
            }

            // a call given its own timeout is waited for until then, not for the usual patience
            $ownDeadline = \is_array($this->awaiting) && $requestId === ($this->awaiting['request_id'] ?? null) ? ($this->awaiting['deadline'] ?? null) : null;
            if (\is_float($ownDeadline) ? microtime(true) >= $ownDeadline : time() - $pending['timestamp'] >= $pending['timeout']) {
                $this->warn('The device did not answer a call in time.', $this->callContext($requestId, $pending['timestamp']) + ['timeout' => $pending['timeout']]);
                $this->abandon($requestId);
                $this->awaiting = $fiber->resume(Error::forInternalError('The device did not respond in time.', $requestId));

                return;
            }
        }
    }

    // nobody waits for this call any more: gone from the mailbox, so that a CLI coming back from a
    // dropped stream (GET /api/cli/rpc/pending) is never handed a command to run late
    private function abandon(string|int $requestId): void
    {
        $sdkId = (string) $requestId;
        $deviceId = $this->device->getId();
        if (null === $deviceId) {
            return;
        }

        try {
            $this->rpcCalls->deleteAnswered($deviceId, $this->externalIds[$sdkId] ?? $sdkId);
        } catch (\Throwable $e) {
            $this->warn('An abandoned device call could not be removed from the mailbox.', ['exception' => $e]);
        }
        unset($this->externalIds[$sdkId], $this->saidWaitingAt[$sdkId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function callContext(string|int $requestId, int|float $startedAt): array
    {
        return ['request_id' => $requestId, 'waited_seconds' => max(0, time() - (int) $startedAt)];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function warn(string $message, array $context = []): void
    {
        $this->logger->warning($message, $context + ['device_id' => $this->device->getId(), 'conversation_id' => $this->conversationId]);
    }

    private function pollResponses(): void
    {
        if (null === $this->state) {
            return;
        }

        $deviceId = $this->device->getId();
        \assert(null !== $deviceId);

        foreach ($this->state->getPendingRequests() as $pending) {
            $sdkId = (string) $pending['request_id'];
            $requestId = $this->externalIds[$sdkId] ?? $sdkId;
            $raw = $this->rpcCalls->pollResponse($deviceId, $requestId);

            if (null === $raw && time() - ($this->saidWaitingAt[$sdkId] ?? 0) >= DeviceRpcCallRepository::WAITING_BEAT_SECONDS) {
                $this->saidWaitingAt[$sdkId] = time();
                $this->rpcCalls->stillWaiting($deviceId, $requestId, new \DateTimeImmutable());
            }

            if (null !== $raw) {
                /** @var array<string, mixed> $response */
                $response = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
                $response['id'] = $pending['request_id'];

                $this->handleMessage(json_encode($response, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
                unset($this->externalIds[$sdkId]);
                // consumed: the row is of no use any more (App\Repository\DeviceRpcCallRepository)
                $this->rpcCalls->deleteAnswered($deviceId, $requestId);
            }
        }
    }
}
