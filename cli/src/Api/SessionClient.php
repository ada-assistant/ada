<?php

declare(strict_types=1);

namespace Ada\Cli\Api;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Agent\Attachment;
use Ada\Cli\Api\Dto\ConversationSnapshot;
use Ada\Cli\Api\Dto\ConversationSummary;
use Ada\Cli\Api\Dto\MeInfo;
use Ada\Cli\Api\Dto\SessionInfo;
use Ada\Cli\Api\Dto\Tier;
use Ada\Cli\Http\ApiClient;
use Ada\Cli\Http\ApiProblemException;
use Ada\Cli\Http\PendingCall;

/**
 * Typed calls onto `/api/cli/*` beyond the auth flow (Ada\Cli\Auth\InteractiveLogin already covers
 * `/device/code` and `/device/token`) — session announce, heartbeat, the chat API, approvals and
 * tiers. One thin layer over Http\ApiClient so a command or the TUI never builds a raw path/JSON
 * payload itself.
 */
final readonly class SessionClient
{
    // up to three memory-model calls on the server, each bounded by its own 90 s
    private const float COMPACT_TIMEOUT_SECONDS = 300.0;

    public function __construct(private ApiClient $client)
    {
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    public function announceSession(array $tools, string $cliVersion, string $platform): SessionInfo
    {
        return SessionInfo::fromArray($this->client->post('/api/cli/session', [
            'tools' => $tools,
            'cli_version' => $cliVersion,
            'platform' => $platform,
        ]));
    }

    public function me(): MeInfo
    {
        return MeInfo::fromArray($this->client->get('/api/cli/me'));
    }

    public function endSession(): void
    {
        $this->client->delete('/api/cli/session');
    }

    /**
     * A clean exit: the server stops offering this process's tools at once instead of after the grace delay.
     */
    public function closeSession(): void
    {
        $this->client->post('/api/cli/session/close', [], 2.0);
    }

    public function heartbeat(): void
    {
        $this->client->post('/api/cli/heartbeat', []);
    }

    /**
     * @param array<string, mixed> $response a raw JSON-RPC response, as produced by
     *                                       Ada\Cli\Mcp\LocalToolServer::handle()
     */
    public function postRpcResponse(array $response): void
    {
        $this->client->post('/api/cli/rpc', $response);
    }

    /**
     * @param list<Attachment> $attachments
     */
    public function startConversation(string $message, AgentDefinition $agent, ?string $tier = null, ?string $reasoning = null, array $attachments = [], ?string $workspace = null): ConversationSnapshot
    {
        return ConversationSnapshot::fromStartResponse($this->send('/api/cli/conversations', self::withoutNulls([
            'message' => $message,
            'prompt' => $agent->prompt,
            'prompt_compact' => $agent->compactPrompt,
            'context' => $agent->context,
            'tier' => $tier,
            'reasoning' => $reasoning,
            'workspace' => $workspace,
        ]), $attachments));
    }

    /**
     * @param list<Attachment> $attachments
     */
    public function appendMessage(string $uuid, string $message, ?string $tier = null, ?string $reasoning = null, array $attachments = []): void
    {
        $this->send(\sprintf('/api/cli/conversations/%s/messages', $uuid), self::withoutNulls([
            'message' => $message,
            'tier' => $tier,
            'reasoning' => $reasoning,
        ]), $attachments);
    }

    /**
     * The conversations linked to this device, most recent activity first.
     *
     * @return list<ConversationSummary>
     */
    public function listConversations(int $limit = 20, ?string $workspace = null): array
    {
        $conversations = $this->client->get('/api/cli/conversations?limit='.$limit.(null === $workspace ? '' : '&workspace='.rawurlencode($workspace)))['conversations'] ?? [];

        return array_map(ConversationSummary::fromArray(...), \is_array($conversations) ? array_values($conversations) : []);
    }

    /**
     * The calls the server still waits on for this process: the ones published while the event stream
     * was down. A server older than the endpoint has none to give.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingRpcCalls(): array
    {
        try {
            $calls = $this->client->get('/api/cli/rpc/pending')['calls'] ?? [];
        } catch (ApiProblemException $e) {
            if (404 === $e->status || 405 === $e->status) {
                return [];
            }

            throw $e;
        }

        return \is_array($calls) ? array_values(array_filter($calls, \is_array(...))) : [];
    }

    public function showConversation(string $uuid): ConversationSnapshot
    {
        return ConversationSnapshot::fromShowResponse($this->client->get(\sprintf('/api/cli/conversations/%s', $uuid)));
    }

    public function stopConversation(string $uuid): void
    {
        $this->client->post(\sprintf('/api/cli/conversations/%s/stop', $uuid), []);
    }

    /**
     * Shares the conversation with the web app, or takes it back; answers what the server now holds.
     */
    public function setWebVisibility(string $uuid, bool $visible): bool
    {
        $data = $this->client->post(\sprintf('/api/cli/conversations/%s/web-visibility', $uuid), ['visible' => $visible]);

        return (bool) ($data['web_visible'] ?? $visible);
    }

    /**
     * Folds the older messages into the conversation's summary; the answer, `{folded: N}`, comes with
     * PendingCall::poll(). The server makes one memory-model call, hence the room to answer.
     */
    public function startCompact(string $uuid): PendingCall
    {
        return $this->client->postLater(\sprintf('/api/cli/conversations/%s/compact', $uuid), [], self::COMPACT_TIMEOUT_SECONDS);
    }

    public function decideApproval(string $uuid, int $approvalId, bool $approve, bool $remember, bool $resubmit = false): void
    {
        $this->client->post(\sprintf('/api/cli/conversations/%s/approvals/%d', $uuid, $approvalId), [
            'decision' => $approve ? 'approve' : 'deny',
            'remember' => $remember,
            // an approval always re-runs the turn server-side; a denial only when asked
            ...($resubmit ? ['resubmit' => true] : []),
        ]);
    }

    /**
     * @return list<Tier>
     */
    public function tiers(): array
    {
        $tiers = $this->client->get('/api/cli/tiers')['tiers'] ?? [];

        return array_map(Tier::fromArray(...), \is_array($tiers) ? $tiers : []);
    }

    /**
     * JSON as ever, a multipart form once files travel with the message.
     *
     * @param array<string, string> $payload
     * @param list<Attachment>      $attachments
     *
     * @return array<string, mixed>
     */
    private function send(string $path, array $payload, array $attachments): array
    {
        return [] === $attachments
            ? $this->client->post($path, $payload)
            : $this->client->postMultipart($path, $payload, $attachments);
    }

    /**
     * @param array<string, string|null> $payload
     *
     * @return array<string, string>
     */
    private static function withoutNulls(array $payload): array
    {
        return array_filter($payload, static fn (mixed $value): bool => null !== $value);
    }
}
