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

use App\Channel\AttachmentDownload;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Slack Web API, as the app of one workspace: the bot token for everything said and read, the
 * app-level token only to open a Socket Mode connection.
 */
class SlackClient
{
    public const string NAME = 'slack';
    private const string API = 'https://slack.com/api/';
    private const string FILES = 'https://files.slack.com/';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ChannelSettingsProvider $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed> Slack's answer, known to be ok
     *
     * @throws ChannelRateLimited
     * @throws SlackApiException
     */
    public function call(string $method, array $parameters = [], bool $asApp = false): array
    {
        return $this->answer($method, $this->httpClient->request('POST', self::API.$method, [
            'auth_bearer' => $this->configured()->required($asApp ? 'app_token' : 'bot_token'),
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => json_encode([] === $parameters ? new \stdClass() : $parameters, \JSON_THROW_ON_ERROR),
            'timeout' => 15,
        ]));
    }

    /**
     * A method that reads (`users.info`, `conversations.replies`): those ignore a JSON body and take
     * their arguments in the query string.
     *
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed> Slack's answer, known to be ok
     *
     * @throws ChannelRateLimited
     * @throws SlackApiException
     */
    public function read(string $method, array $query): array
    {
        return $this->answer($method, $this->httpClient->request('GET', self::API.$method, [
            'auth_bearer' => $this->configured()->required('bot_token'),
            'query' => $query,
            'timeout' => 15,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(string $method, ResponseInterface $response): array
    {
        if (429 === $response->getStatusCode()) {
            throw new ChannelRateLimited(max(1, min(300, (int) ($response->getHeaders(false)['retry-after'][0] ?? 1))));
        }

        $answer = $response->toArray(false);
        if (true !== ($answer['ok'] ?? false)) {
            $error = \is_string($answer['error'] ?? null) ? $answer['error'] : 'http_'.$response->getStatusCode();
            if ('ratelimited' === $error) {
                throw new ChannelRateLimited(1);
            }

            throw new SlackApiException($method, $error);
        }

        return $answer;
    }

    /**
     * A file shared with the app, at the address its event gave: only Slack's own file host is
     * ever asked, with the bot token, and a redirect (to a sign-in page) is not followed.
     *
     * @return string the path of a temporary file
     *
     * @throws ChannelRateLimited
     * @throws \RuntimeException
     */
    public function downloadFile(string $url, int $maxBytes): string
    {
        if (!str_starts_with($url, self::FILES)) {
            throw new \RuntimeException('That is not the address of a Slack file.');
        }

        return AttachmentDownload::toTemporaryFile($this->httpClient, $this->httpClient->request('GET', $url, ['auth_bearer' => $this->configured()->required('bot_token'), 'timeout' => 30, 'max_redirects' => 0]), $maxBytes);
    }

    // where to open the WebSocket: a single-use address, valid for one connection
    public function socketUrl(): string
    {
        $url = $this->call('apps.connections.open', asApp: true)['url'] ?? null;

        return \is_string($url) && str_starts_with($url, 'wss://') ? $url : throw new \RuntimeException('Slack gave no Socket Mode address.');
    }

    public function configured(): ChannelSettings
    {
        return $this->settings->for(self::NAME) ?? throw new \RuntimeException('Slack is not set up under "channels" in the configuration.');
    }
}
