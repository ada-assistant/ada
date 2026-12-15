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

namespace App\Tests\Channel\Slack;

use App\Channel\ChannelSettings;
use App\Channel\ChannelSettingsProvider;
use App\Channel\Slack\SlackClient;
use App\Enum\PrivacyLevel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class SlackTestCase extends TestCase
{
    protected const string BOT = 'U0BOT';
    protected const string TEAM = 'T0TEAM';

    /** @var list<array{0: string, 1: array<string, mixed>, 2: string}> the method, the parameters and the token of every call */
    protected array $calls = [];

    /**
     * A client whose API answers what $answer returns for each call (merged into `{"ok": true}`),
     * or a MockResponse as it is.
     *
     * @param (callable(string, array<string, mixed>): (array<string, mixed>|MockResponse|null))|null $answer
     * @param array<string, mixed>                                                                    $options
     */
    protected function client(?callable $answer = null, array $options = []): SlackClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $requestOptions) use ($answer): MockResponse {
            $apiMethod = substr((string) strtok($url, '?'), \strlen('https://slack.com/api/'));
            // a method that reads takes its arguments in the query string, and no body at all
            if ('GET' === $method) {
                self::assertSame('', (string) ($requestOptions['body'] ?? ''), 'Slack refuses a body on a GET.');
                parse_str((string) parse_url($url, \PHP_URL_QUERY), $parameters);
            } else {
                $parameters = json_decode((string) ($requestOptions['body'] ?? '{}'), true) ?: [];
            }
            /** @var array<string, mixed> $parameters */
            $token = '';
            foreach ($requestOptions['headers'] ?? [] as $header) {
                if (str_starts_with(strtolower($header), 'authorization: bearer ')) {
                    $token = substr($header, 22);
                }
            }
            $this->calls[] = [$apiMethod, $parameters, $token];

            $result = null !== $answer ? $answer($apiMethod, $parameters) : null;
            if ($result instanceof MockResponse) {
                return $result;
            }
            $result ??= match ($apiMethod) {
                'auth.test' => ['user_id' => self::BOT, 'team_id' => self::TEAM],
                'apps.connections.open' => ['url' => 'wss://wss-primary.slack.com/link/?ticket=single-use'],
                'chat.postMessage' => ['ts' => '1700000000.'.str_pad((string) \count($this->calls), 6, '0', \STR_PAD_LEFT)],
                'conversations.open' => ['channel' => ['id' => 'D0LEA']],
                default => [],
            };

            return new MockResponse(json_encode($result + ['ok' => true], \JSON_THROW_ON_ERROR));
        });

        $settings = $this->createStub(ChannelSettingsProvider::class);
        $settings->method('for')->willReturn(new ChannelSettings('slack', PrivacyLevel::PUBLIC, $options + ['bot_token' => 'xoxb-bot', 'app_token' => 'xapp-app']));

        return new SlackClient($http, $settings);
    }

    /**
     * @return list<string>
     */
    protected function methods(): array
    {
        return array_column($this->calls, 0);
    }
}
