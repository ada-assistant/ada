<?php

declare(strict_types=1);

namespace Ada\Cli\Api;

use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A thin wrapper over `EventSourceHttpClient` for one Mercure hub connection, subscribed to one or
 * more topics at once — the device's own RPC topic, and once a conversation is open, its events
 * topic too (App\Mercure\DeviceMercureTokenFactory mints a JWT scoped to exactly those topics, see
 * `forSession()`/`forConversation()`). Mercure delivers events from either topic over the same
 * stream with no topic marker of its own, so a caller disambiguates by payload shape — a JSON-RPC
 * message (device topic) carries `jsonrpc`/`method`, an `App\Mercure\ConversationEventPublisher`
 * event carries `type`.
 *
 * `EventSourceHttpClient` reconnects on its own when the hub closes the connection (SSE spec
 * behaviour, `Last-Event-ID` replay handled internally) — this class only re-opens explicitly via
 * `subscribe()` when the *topics or JWT* change (a fresh conversation, a renewed token), which the
 * underlying client has no way to know about by itself.
 *
 * The hub URL is a `subscribe()` argument, not a constructor one: it is only learned from
 * `POST /api/cli/session`'s own response (App\Controller\Api\CliSessionController::announce()),
 * which is called after this class already needs to exist — a conversation's own start/show
 * response never repeats it, only a fresh `jwt`/`topics` pair — so the caller (Ada\Cli\Session\ChatSession) remembers it once and passes it again
 * on every subsequent re-subscribe.
 */
final class SseSubscriber
{
    private ?ResponseInterface $response = null;
    private bool $established = false;

    public function __construct(
        private readonly EventSourceHttpClient $client,
    ) {
    }

    /**
     * @param list<string> $topics
     */
    public function subscribe(string $hubUrl, array $topics, string $jwt): void
    {
        $this->assertSecureHub($hubUrl);
        $this->close();
        $this->established = false;

        $query = implode('&', array_map(static fn (string $topic): string => 'match='.rawurlencode($topic), $topics));
        $separator = str_contains($hubUrl, '?') ? '&' : '?';

        $this->response = $this->client->connect($hubUrl.$separator.$query, [
            'headers' => ['Authorization' => 'Bearer '.$jwt],
        ]);
    }

    /**
     * `hub_url` is server-supplied (App\Controller\Api\CliSessionController::announce()'s own
     * response), not something the user typed with `--server` — Ada\Cli\Http\ApiClient's own
     * `assertSecureServer()` only ever validates the *API* base URL, so without this check a
     * hostile or compromised server could redirect the device to an attacker-controlled hub over
     * plain HTTP and read the subscriber JWT (App\Mercure\DeviceMercureTokenFactory's own bearer
     * token, carrying subscribe access to the device's RPC topic and, once a conversation is open,
     * its events topic) straight off the wire. Same rule as assertSecureServer, applied at the one
     * place every subscribe() call — the initial announce() and every later conversation-scoped
     * re-subscribe — has to go through.
     */
    private function assertSecureHub(string $hubUrl): void
    {
        $host = parse_url($hubUrl, \PHP_URL_HOST);
        $scheme = parse_url($hubUrl, \PHP_URL_SCHEME);
        $isLocal = \in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ('https' !== $scheme && !$isLocal) {
            throw new \InvalidArgumentException(\sprintf('Refusing to subscribe to the Mercure hub at "%s" over a non-HTTPS connection.', $hubUrl));
        }
    }

    public function isConnected(): bool
    {
        return null !== $this->response;
    }

    /**
     * Whether the hub answered the current subscription: connected only says a request was made, and
     * a hub that is down keeps it "connected" while EventSourceHttpClient retries it by itself.
     */
    public function isEstablished(): bool
    {
        return $this->established && null !== $this->response;
    }

    /**
     * Reads whatever has arrived within the timeout — a non-blocking pump step, meant to be
     * called from a `Tui::onTick()` hook. Never blocks longer than `$timeoutSeconds`.
     *
     * @return array<string, mixed>|null the decoded JSON payload, or null when nothing arrived,
     *                                   the payload wasn't valid JSON, or the stream just closed
     *                                   (isConnected() then reports false — the caller decides
     *                                   whether and how to re-subscribe)
     */
    public function poll(float $timeoutSeconds = 0.05): ?array
    {
        if (null === $this->response) {
            return null;
        }

        foreach ($this->client->stream($this->response, $timeoutSeconds) as $chunk) {
            if ($chunk->isTimeout()) {
                return null;
            }

            if ($chunk->isFirst()) {
                $this->established = true;
            }

            if ($chunk->isLast()) {
                $this->response = null;

                return null;
            }

            if ($chunk instanceof ServerSentEvent && '' !== $chunk->getData()) {
                $decoded = json_decode($chunk->getData(), true);

                return \is_array($decoded) ? $decoded : null;
            }
        }

        return null;
    }

    public function close(): void
    {
        $this->response?->cancel();
        $this->response = null;
    }
}
