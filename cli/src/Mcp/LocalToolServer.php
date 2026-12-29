<?php

declare(strict_types=1);

namespace Ada\Cli\Mcp;

use Ada\Cli\Version;

/**
 * A hand-rolled, minimal JSON-RPC 2.0 dispatcher for the three messages this bridge actually
 * exchanges: `initialize`, `notifications/initialized`, and `tools/call` (`tools/list` is
 * answered too, for completeness and testability, but the real bridge never sends it — the
 * schema already reached the server via `POST /api/cli/session`, see App\Mcp\McpSnapshotBuilder).
 *
 * This deliberately does **not** use `mcp/sdk`'s `Server\Builder` + `Server\Stateless\StatelessProtocol`,
 * the obvious choice. Verified while
 * implementing this class: `StatelessProtocol` only serves the "modern" 2026-07-28 era, which has
 * no handshake at all and requires an `_meta.protocolVersion` on every request
 * (`RequestMeta::fromParams()` throws otherwise). But App\Mcp\McpConnectionFactory (it lives in `src/`) never calls `setProtocolVersion()`
 * on the vendor `Client\Builder`, so `Mcp\Client\Protocol` defaults to the *handshake-era*
 * `ProtocolVersion::V2025_11_25` and always sends a real `initialize` request first — a method
 * `StatelessProtocol` denies outright as removed. The two eras of the same SDK cannot talk to each
 * other; hand-rolling the three messages this specific bridge needs is simpler and fully
 * deterministic than fighting that mismatch.
 */
final readonly class LocalToolServer
{
    private const string PROTOCOL_VERSION = '2025-11-25';
    private const string SERVER_NAME = 'ada-cli';

    public function __construct(
        private ToolRegistry $registry,
        private ToolCallHandler $toolCallHandler,
    ) {
    }

    /**
     * @return string|null the JSON-RPC response, or null for a notification (no response expected)
     */
    public function handle(string $rawJson): ?string
    {
        try {
            $decoded = json_decode($rawJson, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->errorResponse(null, -32700, 'Parse error.');
        }

        if (!\is_array($decoded)) {
            return $this->errorResponse(null, -32600, 'A JSON-RPC message must be a JSON object.');
        }

        $id = $decoded['id'] ?? null;
        if (!\is_string($id) && !\is_int($id)) {
            $id = null;
        }
        $isNotification = !\array_key_exists('id', $decoded) || null === $decoded['id'];

        $method = $decoded['method'] ?? null;
        if (!\is_string($method) || '' === $method) {
            return $isNotification ? null : $this->errorResponse($id, -32600, 'A JSON-RPC message must carry a "method".');
        }

        return match ($method) {
            'initialize' => $isNotification ? null : $this->handleInitialize($id),
            'notifications/initialized', 'notifications/cancelled' => null,
            'tools/list' => $isNotification ? null : $this->handleToolsList($id),
            'tools/call' => $this->handleToolsCall($decoded['params'] ?? null, $id, $isNotification),
            default => $isNotification ? null : $this->errorResponse($id, -32601, \sprintf('Method not found: %s', $method)),
        };
    }

    private function handleInitialize(string|int $id): string
    {
        return $this->encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => self::SERVER_NAME, 'version' => Version::TAG],
            ],
        ]);
    }

    private function handleToolsList(string|int $id): string
    {
        return $this->encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => ['tools' => $this->registry->toAnnouncement()],
        ]);
    }

    private function handleToolsCall(mixed $params, string|int|null $id, bool $isNotification): ?string
    {
        // a notification expects no answer *and gets no answer to send one for* — the server's
        // own McpToolbox always sends a real request with an id (send() in
        // App\Mcp\Transport\ReverseTransport writes a mailbox row precisely because it expects a
        // reply), so a "tools/call" notification is not a legitimate message this bridge ever
        // produces. Running the tool anyway — silently, with no response and so nothing to
        // acknowledge or contest — would be the one way a message on this connection could
        // execute without ever being traceable back to a request/response pair.
        if ($isNotification) {
            return null;
        }

        if (!\is_array($params) || !isset($params['name']) || !\is_string($params['name'])) {
            return $this->errorResponse($id, -32602, 'Invalid params: "name" is required.');
        }

        $arguments = \is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $meta = \is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $forSession = \is_string($meta['ada/session'] ?? null) ? $meta['ada/session'] : null;
        $forConversation = \is_string($meta['ada/conversation'] ?? null) ? $meta['ada/conversation'] : null;
        $result = $this->toolCallHandler->handle($params['name'], $arguments, $forSession, $forConversation, true === ($meta['ada/subagent'] ?? null), \is_int($meta['ada/timeout'] ?? null) ? $meta['ada/timeout'] : null);

        \assert(null !== $id);

        return $this->encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'content' => [['type' => 'text', 'text' => $result->text], ...(null === $result->note ? [] : [['type' => 'text', 'text' => $result->note]])],
                'isError' => $result->isError,
            ],
        ]);
    }

    private function errorResponse(string|int|null $id, int $code, string $message): ?string
    {
        if (null === $id) {
            return null;
        }

        return $this->encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        // a note or an error may quote a file as it is on disk: a byte that is not UTF-8 must not lose the answer of a call that ran
        return json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
