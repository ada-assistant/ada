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

use App\Channel\AttachmentDownload;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The few calls of the Mattermost REST API (v4) Ada makes, as its bot account. The server is the
 * operator's own ("channels.mattermost.base_url"): it is reached with the default client, private
 * network included.
 *
 * @phpstan-type Post array{id: string, user_id: string, channel_id: string, root_id: string, message: string, type: string, create_at: int, props?: array<string, mixed>, file_ids?: list<string>, metadata?: array{files?: list<array{id?: string, name?: string, size?: int}>}}
 */
class MattermostClient
{
    public const string NAME = 'mattermost';
    // what every server accepts; a recent one holds far more and says so in its client configuration
    public const int DEFAULT_MAX_POST_SIZE = 16383;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ChannelSettingsProvider $settings,
    ) {
    }

    public function botUserId(): string
    {
        return (string) ($this->request('GET', '/users/me')['id'] ?? throw new \RuntimeException('Mattermost did not say who the bot is.'));
    }

    public function maxPostSize(): int
    {
        $size = (int) ($this->request('GET', '/config/client', query: ['format' => 'old'])['MaxPostSize'] ?? 0);

        return $size > 0 ? $size : self::DEFAULT_MAX_POST_SIZE;
    }

    /**
     * @param array<string, mixed> $props
     *
     * @return string the id of the post
     */
    public function createPost(string $channelId, string $message, string $rootId = '', array $props = []): string
    {
        $body = ['channel_id' => $channelId, 'message' => $message, 'root_id' => $rootId];
        if ([] !== $props) {
            $body['props'] = $props;
        }

        return (string) ($this->request('POST', '/posts', $body)['id'] ?? throw new \RuntimeException('Mattermost created a post without an id.'));
    }

    /**
     * @param array<string, mixed>|null $props null leaves them as they are
     */
    public function patchPost(string $postId, string $message, ?array $props = null): void
    {
        $this->request('PUT', '/posts/'.rawurlencode($postId).'/patch', null === $props ? ['message' => $message] : ['message' => $message, 'props' => $props]);
    }

    // the direct message channel between the bot and that person, created when it does not exist yet
    public function directChannel(string $botUserId, string $userId): string
    {
        return (string) ($this->request('POST', '/channels/direct', [$botUserId, $userId])['id'] ?? throw new \RuntimeException('Mattermost opened a direct channel without an id.'));
    }

    /**
     * @return list<Post> oldest first
     */
    public function thread(string $rootId): array
    {
        return self::ordered($this->request('GET', '/posts/'.rawurlencode($rootId).'/thread'));
    }

    /**
     * What was posted **or edited** in a channel since then, 1000 at most: the caller keeps what it needs.
     *
     * @return list<Post> oldest first
     */
    public function postsSince(string $channelId, int $sinceMs): array
    {
        return self::ordered($this->request('GET', '/channels/'.rawurlencode($channelId).'/posts', query: ['since' => $sinceMs]));
    }

    /**
     * What each person chose to be called: their full name, else their nickname, else their username.
     *
     * @param list<string> $userIds
     *
     * @return array<string, string> by user id
     */
    public function displayNames(array $userIds): array
    {
        $names = [];
        foreach ([] === $userIds ? [] : $this->request('POST', '/users/ids', $userIds) as $user) {
            if (!\is_array($user) || !\is_string($user['id'] ?? null)) {
                continue;
            }
            $full = trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? ''));
            $names[$user['id']] = match (true) {
                '' !== $full => $full,
                '' !== ($user['nickname'] ?? '') => (string) $user['nickname'],
                default => (string) ($user['username'] ?? ''),
            };
        }

        return $names;
    }

    /**
     * @return string the path of a temporary file
     *
     * @throws ChannelRateLimited
     */
    public function downloadFile(string $fileId, int $maxBytes): string
    {
        if (1 !== preg_match('/^[a-z0-9]{26}$/', $fileId)) {
            throw new \RuntimeException('That is not the id of a Mattermost file.');
        }

        return AttachmentDownload::toTemporaryFile($this->httpClient, $this->httpClient->request('GET', $this->baseUrl().'/api/v4/files/'.$fileId, ['auth_bearer' => $this->token(), 'timeout' => 30]), $maxBytes);
    }

    public function typing(string $botUserId, string $channelId, string $rootId = ''): void
    {
        $this->request('POST', '/users/'.rawurlencode($botUserId).'/typing', ['channel_id' => $channelId, 'parent_id' => $rootId]);
    }

    public function websocketUrl(): string
    {
        return preg_replace('#^http#i', 'ws', $this->baseUrl()).'/api/v4/websocket';
    }

    public function token(): string
    {
        return $this->configured()->required('bot_token');
    }

    public function configured(): ChannelSettings
    {
        return $this->settings->for(self::NAME) ?? throw new \RuntimeException('Mattermost is not set up under "channels" in the configuration.');
    }

    private function baseUrl(): string
    {
        $url = rtrim($this->configured()->required('base_url'), '/');

        return 1 === preg_match('#^https?://[^/\s]+#i', $url) ? $url : throw new \RuntimeException('Ada config: "channels.mattermost.base_url" must be an http(s) URL.');
    }

    /**
     * @param array<mixed>|null    $json
     * @param array<string, mixed> $query
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $json = null, array $query = []): array
    {
        $options = ['auth_bearer' => $this->token(), 'query' => $query, 'timeout' => 15];
        if (null !== $json) {
            $options['json'] = $json;
        }

        $response = $this->httpClient->request($method, $this->baseUrl().'/api/v4'.$path, $options);
        $status = $response->getStatusCode();
        if (429 === $status) {
            throw new ChannelRateLimited(self::retryAfter($response));
        }
        if ($status >= 400) {
            // the id of Mattermost's own error, never the body: it may quote what was sent
            $id = $response->toArray(false)['id'] ?? 'unknown';

            throw new \RuntimeException(\sprintf('Mattermost answered %d (%s) to %s %s.', $status, \is_string($id) ? $id : 'unknown', $method, preg_replace('#/[a-z0-9]{26}#', '/{id}', $path)));
        }

        return '' === $response->getContent() ? [] : $response->toArray();
    }

    private static function retryAfter(ResponseInterface $response): int
    {
        $headers = $response->getHeaders(false);
        $seconds = (int) ($headers['x-ratelimit-reset'][0] ?? $headers['retry-after'][0] ?? 1);

        return max(1, min(300, $seconds));
    }

    /**
     * @param array<string, mixed> $list a post list: {order: [id…] newest first, posts: {id: post}}
     *
     * @return list<Post>
     */
    private static function ordered(array $list): array
    {
        $posts = \is_array($list['posts'] ?? null) ? array_values($list['posts']) : [];
        usort($posts, static fn (array $a, array $b): int => [$a['create_at'] ?? 0, $a['id'] ?? ''] <=> [$b['create_at'] ?? 0, $b['id'] ?? '']);

        return $posts;
    }
}
