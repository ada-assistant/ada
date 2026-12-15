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

namespace App\Channel\Mattermost;

use App\Channel\ChannelGatewayInterface;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\InboundEvent;
use App\Channel\Socket\JsonSocketFactory;
use App\Repository\ChannelThreadRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Listens to a Mattermost server over its WebSocket, as the bot account: no public URL is needed.
 * It returns when the connection is lost; its supervisor starts it again, and what was posted
 * meanwhile in the conversations it knows is read back over REST.
 *
 * @phpstan-import-type Post from MattermostClient
 */
final readonly class MattermostGateway implements ChannelGatewayInterface
{
    // the server pings well within that: a longer silence is a dead connection
    private const int SILENCE_SECONDS = 90;
    private const float POLL_SECONDS = 2.0;
    private const int CATCH_UP_CHANNELS = 200;
    private const string CURSOR = 'channel.mattermost.last_post_at';

    public function __construct(
        private MattermostClient $client,
        private JsonSocketFactory $sockets,
        private ChannelThreadRepository $threads,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return MattermostClient::NAME;
    }

    public function listen(callable $emit, callable $shouldStop): void
    {
        $botUserId = $this->client->botUserId();
        $socket = $this->sockets->open($this->client->websocketUrl());

        try {
            $socket->send(['seq' => 1, 'action' => 'authentication_challenge', 'data' => ['token' => $this->client->token()]]);
            // connected before catching up: nothing posted in between is missed, and the dedupe key absorbs the overlap
            $this->catchUp($botUserId, $emit);

            $lastFrameAt = $this->clock->now()->getTimestamp();
            while (!$shouldStop()) {
                $frame = $socket->receive(self::POLL_SECONDS);
                $now = $this->clock->now()->getTimestamp();
                if (null === $frame) {
                    if ($now - $lastFrameAt > self::SILENCE_SECONDS) {
                        $this->logger->warning('The Mattermost WebSocket went silent; reconnecting.');

                        return;
                    }
                    continue;
                }

                $lastFrameAt = $now;
                if ('posted' !== ($frame['event'] ?? null) || !\is_array($frame['data'] ?? null)) {
                    continue;
                }

                $post = json_decode((string) ($frame['data']['post'] ?? ''), true);
                if (!\is_array($post)) {
                    continue;
                }
                /** @var Post $post */
                $mentioned = \in_array($botUserId, (array) json_decode((string) ($frame['data']['mentions'] ?? '[]'), true), true);
                $event = $this->eventOf($post, $botUserId, 'D' === ($frame['data']['channel_type'] ?? null), $mentioned, ltrim((string) ($frame['data']['sender_name'] ?? ''), '@'));
                if (null !== $event) {
                    $emit($event);
                }
                $this->remember((int) $post['create_at']);
            }
        } catch (\RuntimeException $e) {
            // never the message of a transport error in a log: it may quote the handshake, token included
            $this->logger->warning('The Mattermost WebSocket was lost; reconnecting.', ['error' => $e::class]);
        } finally {
            $socket->close();
        }
    }

    /**
     * @param Post $post
     */
    private function eventOf(array $post, string $botUserId, bool $direct, bool $mentioned, string $senderName): ?InboundEvent
    {
        // the bot itself, a system post (someone joined…), another bot or an integration
        if ($post['user_id'] === $botUserId || '' !== $post['type'] || 'true' === ($post['props']['from_bot'] ?? null) || isset($post['props']['from_webhook'])) {
            return null;
        }
        // in a channel, only what names the bot: the rest is not addressed to it
        if (!$direct && !$mentioned) {
            return null;
        }
        $allowed = $this->client->configured()->strings('allowed_channels');
        if (!$direct && [] !== $allowed && !\in_array($post['channel_id'], $allowed, true)) {
            return null;
        }

        return InboundEvent::message(
            MattermostClient::NAME,
            $post['id'],
            new ExternalUser($post['user_id'], $senderName),
            MattermostThread::key($post['channel_id'], '' !== $post['root_id'] ? $post['root_id'] : $post['id']),
            $direct,
            $post['message'],
            $post['id'],
            attachments: self::filesOf($post),
        );
    }

    /**
     * @param Post $post
     *
     * @return list<InboundAttachment>
     */
    private static function filesOf(array $post): array
    {
        $files = [];
        foreach ($post['metadata']['files'] ?? [] as $file) {
            if (\is_string($file['id'] ?? null)) {
                $files[] = new InboundAttachment($file['id'], (string) ($file['name'] ?? 'attachment'), \is_int($file['size'] ?? null) ? $file['size'] : null);
            }
        }

        // an older server names the files without describing them
        if ([] === $files) {
            foreach ($post['file_ids'] ?? [] as $id) {
                $files[] = new InboundAttachment($id, 'attachment');
            }
        }

        return $files;
    }

    /**
     * @param callable(InboundEvent): void $emit
     */
    private function catchUp(string $botUserId, callable $emit): void
    {
        $item = $this->cache->getItem(self::CURSOR);
        $since = $item->isHit() ? (int) $item->get() : 0;
        if ($since <= 0) {
            return;
        }

        foreach ($this->threads->findRecentDirectKeys(MattermostClient::NAME, self::CATCH_UP_CHANNELS) as $key) {
            $channelId = explode(':', $key, 2)[0];
            // "since" also returns the posts edited meanwhile: only what was written after the cut is new
            foreach ($this->client->postsSince($channelId, $since) as $post) {
                if ($post['create_at'] > $since && null !== $event = $this->eventOf($post, $botUserId, true, false, '')) {
                    $emit($event);
                    $this->remember((int) $post['create_at']);
                }
            }
        }
    }

    private function remember(int $createAt): void
    {
        $item = $this->cache->getItem(self::CURSOR);
        if (!$item->isHit() || $createAt > (int) $item->get()) {
            $item->set($createAt);
            $this->cache->save($item);
        }
    }
}
