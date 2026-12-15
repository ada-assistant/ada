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

namespace App\Tests\Channel\Telegram;

use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Channel\Telegram\TelegramClient;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class TelegramTestCase extends TestCase
{
    protected const string TOKEN = '123456:secret-bot-token';

    /** @var list<array{0: string, 1: array<string, mixed>}> the method and the parameters of every call */
    protected array $calls = [];

    /**
     * A client whose API answers what $answer returns for each call: a result, or a whole
     * Telegram answer when it has an "ok" key. An exception is thrown as a transport failure.
     *
     * @param (callable(string, array<string, mixed>): mixed)|null $answer
     */
    protected function client(?callable $answer = null): TelegramClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            self::assertStringStartsWith('https://api.telegram.org/bot'.self::TOKEN.'/', $url);
            $apiMethod = substr($url, \strlen('https://api.telegram.org/bot'.self::TOKEN.'/'));
            /** @var array<string, mixed> $parameters */
            $parameters = json_decode((string) ($options['body'] ?? '{}'), true) ?: [];
            $this->calls[] = [$apiMethod, $parameters];

            $result = null !== $answer ? $answer($apiMethod, $parameters) : true;
            if ($result instanceof \Throwable) {
                return new MockResponse('', ['error' => 'connection refused for '.$url]);
            }
            $body = \is_array($result) && \array_key_exists('ok', $result) ? $result : ['ok' => true, 'result' => $result];

            return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), ['http_code' => true === $body['ok'] ? 200 : (int) ($body['error_code'] ?? 400)]);
        });

        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturn(new ChannelSettings('telegram', PrivacyLevel::PUBLIC, ['bot_token' => self::TOKEN]));

        return new TelegramClient($http, $settings);
    }

    /**
     * @return list<string>
     */
    protected function methods(): array
    {
        return array_column($this->calls, 0);
    }
}
