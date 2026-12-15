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

namespace App\Channel\Slack;

use App\Channel\ChannelGatewayInterface;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\InboundEvent;
use App\Channel\Socket\JsonSocketFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Listens to a Slack workspace in Socket Mode: a WebSocket the app opens, so no public URL and no
 * request signature. Slack sends each event in an envelope and sends it again until the envelope
 * is acknowledged, which is done only once the event is queued. Slack closes a connection every
 * hour or so: the listener then returns and its supervisor starts a fresh one.
 */
final readonly class SlackGateway implements ChannelGatewayInterface
{
    private const int SILENCE_SECONDS = 90;
    private const float POLL_SECONDS = 2.0;
    // what people write: no subtype, or one of those that still carry a message of theirs
    private const array WRITTEN_SUBTYPES = ['file_share', 'thread_broadcast', 'me_message'];

    public function __construct(
        private SlackClient $client,
        private JsonSocketFactory $sockets,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return SlackClient::NAME;
    }

    public function listen(callable $emit, callable $shouldStop): void
    {
        $identity = $this->client->call('auth.test');
        $botUserId = (string) ($identity['user_id'] ?? '');
        $teamId = $this->client->configured()->string('team_id', (string) ($identity['team_id'] ?? ''));
        $socket = $this->sockets->open($this->client->socketUrl());

        try {
            $lastFrameAt = $this->clock->now()->getTimestamp();
            while (!$shouldStop()) {
                $frame = $socket->receive(self::POLL_SECONDS);
                $now = $this->clock->now()->getTimestamp();
                if (null === $frame) {
                    if ($now - $lastFrameAt > self::SILENCE_SECONDS) {
                        $this->logger->warning('The Slack connection went silent; reconnecting.');

                        return;
                    }
                    continue;
                }
                $lastFrameAt = $now;

                // Slack is about to close this connection, or already refreshed it
                if ('disconnect' === ($frame['type'] ?? null)) {
                    return;
                }

                $envelopeId = $frame['envelope_id'] ?? null;
                if (!\is_string($envelopeId)) {
                    continue;
                }

                $payload = \is_array($frame['payload'] ?? null) ? $frame['payload'] : [];
                $event = match ($frame['type'] ?? null) {
                    'events_api' => $this->messageOf($payload, $botUserId, $teamId),
                    'interactive' => $this->clickOf($payload, $teamId),
                    default => null,
                };
                if (null !== $event) {
                    $emit($event);
                }
                // after the event is queued: an envelope left unanswered is sent again
                $socket->send(['envelope_id' => $envelopeId]);
            }
        } catch (\RuntimeException $e) {
            $this->logger->warning('The Slack connection was lost; reconnecting.', ['error' => $e->getMessage()]);
        } finally {
            $socket->close();
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function messageOf(array $payload, string $botUserId, string $teamId): ?InboundEvent
    {
        $event = \is_array($payload['event'] ?? null) ? $payload['event'] : [];
        if ('message' !== ($event['type'] ?? null) || ($payload['team_id'] ?? null) !== $teamId) {
            return null;
        }

        // an edit, a deletion, a join… or a program: only what a person just wrote is answered
        $subtype = $event['subtype'] ?? null;
        if ((null !== $subtype && !\in_array($subtype, self::WRITTEN_SUBTYPES, true)) || true === ($event['hidden'] ?? false) || isset($event['bot_id'])) {
            return null;
        }

        $user = $event['user'] ?? null;
        $channel = $event['channel'] ?? null;
        $ts = $event['ts'] ?? null;
        if (!\is_string($user) || !\is_string($channel) || !\is_string($ts) || $user === $botUserId) {
            return null;
        }

        $raw = (string) ($event['text'] ?? '');
        $direct = 'im' === ($event['channel_type'] ?? null);
        // in a channel, only what names the bot: the rest is not addressed to it
        if (!$direct && !str_contains($raw, '<@'.$botUserId.'>')) {
            return null;
        }
        $allowed = $this->client->configured()->strings('allowed_channels');
        if (!$direct && [] !== $allowed && !\in_array($channel, $allowed, true)) {
            return null;
        }

        return InboundEvent::message(
            SlackClient::NAME,
            \is_string($payload['event_id'] ?? null) ? $payload['event_id'] : $channel.'|'.$ts,
            new ExternalUser($user),
            SlackThread::key($channel, \is_string($event['thread_ts'] ?? null) ? $event['thread_ts'] : $ts),
            $direct,
            SlackText::incoming($raw, $botUserId),
            $ts,
            attachments: self::filesOf($event),
        );
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return list<InboundAttachment>
     */
    private static function filesOf(array $event): array
    {
        $files = [];
        foreach (\is_array($event['files'] ?? null) ? $event['files'] : [] as $file) {
            $url = \is_array($file) ? ($file['url_private_download'] ?? $file['url_private'] ?? null) : null;
            if (\is_string($url)) {
                $files[] = new InboundAttachment($url, (string) ($file['name'] ?? 'attachment'), \is_int($file['size'] ?? null) ? $file['size'] : null);
            }
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function clickOf(array $payload, string $teamId): ?InboundEvent
    {
        $user = $payload['user']['id'] ?? null;
        $channel = $payload['channel']['id'] ?? null;
        $ts = $payload['message']['ts'] ?? $payload['container']['message_ts'] ?? null;
        $value = $payload['actions'][0]['value'] ?? null;
        if ('block_actions' !== ($payload['type'] ?? null) || ($payload['team']['id'] ?? null) !== $teamId || !\is_string($user) || !\is_string($channel) || !\is_string($ts) || !\is_string($value)) {
            return null;
        }

        $root = \is_string($payload['message']['thread_ts'] ?? null) ? $payload['message']['thread_ts'] : $ts;

        // the same button clicked twice is one decision
        return InboundEvent::action(SlackClient::NAME, 'click|'.$ts.'|'.$value, new ExternalUser($user, (string) ($payload['user']['username'] ?? '')), SlackThread::key($channel, $root), str_starts_with($channel, 'D'), $value, $ts);
    }
}
