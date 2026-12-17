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

namespace App\Tests\Channel\Mattermost;

use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Channel\Mattermost\MattermostClient;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class MattermostTestCase extends TestCase
{
    protected const string BOT = 'botbotbotbotbotbotbotbotbo';
    protected const string TOKEN = 't0ken-of-the-bot';

    /** @var list<array{method: string, url: string, body: mixed, auth: string}> */
    protected array $requests = [];

    /**
     * A client whose server answers what $answer returns for each call (an array is a JSON body).
     *
     * @param (callable(string, string, mixed): (MockResponse|array<mixed>))|null $answer  receives the method, the path and the decoded body
     * @param array<string, mixed>                                                $options
     */
    protected function client(?callable $answer = null, array $options = []): MattermostClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $requestOptions) use ($answer): MockResponse {
            $body = isset($requestOptions['body']) && \is_string($requestOptions['body']) && '' !== $requestOptions['body'] ? json_decode($requestOptions['body'], true) : null;
            $path = (string) preg_replace('#^https://chat\.example\.com/api/v4#', '', $url);
            $this->requests[] = ['method' => $method, 'url' => $path, 'body' => $body, 'auth' => implode(' ', array_filter($requestOptions['headers'] ?? [], static fn (string $h): bool => str_starts_with(strtolower($h), 'authorization')))];

            $response = null !== $answer ? $answer($method, $path, $body) : null;
            $response ??= match (true) {
                '/users/me' === $path => ['id' => self::BOT],
                str_starts_with($path, '/config/client') => ['MaxPostSize' => '20000'],
                '/posts' === $path => ['id' => 'post'.\count($this->requests)],
                '/channels/direct' === $path => ['id' => 'dmchannel'],
                default => [],
            };

            return $response instanceof MockResponse ? $response : new MockResponse(json_encode($response, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });

        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturn(new ChannelSettings('mattermost', PrivacyLevel::PUBLIC, $options + ['base_url' => 'https://chat.example.com/', 'bot_token' => self::TOKEN]));

        return new MattermostClient($http, $settings);
    }

    /**
     * @return list<string> "METHOD path" of every call made
     */
    protected function calls(): array
    {
        return array_map(static fn (array $r): string => $r['method'].' '.$r['url'], $this->requests);
    }
}
