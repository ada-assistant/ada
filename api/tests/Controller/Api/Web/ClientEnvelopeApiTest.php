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

namespace App\Tests\Controller\Api\Web;

use App\Factory\UserFactory;
use App\Logging\ClientEventRelay;
use App\Tests\Logging\ClientEventSanitizerTest;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ClientEnvelopeApiTest extends WebTestCase
{
    private const DSN = 'https://publickey@tracker.example.com/7';

    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $sent = [];

    private TestHandler $logs;

    private function client(?string $dsn, int $trackerStatus = 200, string $ip = '10.0.0.1'): KernelBrowser
    {
        $client = self::createClient([], ['REMOTE_ADDR' => $ip]);
        $client->disableReboot();

        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($trackerStatus): MockResponse {
            $this->sent[] = ['url' => $url, 'options' => $options];

            return new MockResponse('{}', ['http_code' => $trackerStatus]);
        });
        self::getContainer()->set(ClientEventRelay::class, new ClientEventRelay($http, new NullLogger(), $dsn));

        $logger = self::getContainer()->get('monolog.logger.client');
        \assert($logger instanceof Logger);
        $this->logs = new TestHandler();
        $logger->pushHandler($this->logs);

        return $client;
    }

    /**
     * @param list<array{0: array<string, mixed>, 1: string}>|null $items
     */
    private function envelope(?array $items = null): string
    {
        return ClientEventSanitizerTest::envelope($items ?? [[['type' => 'event'], (string) json_encode(ClientEventSanitizerTest::event())]]);
    }

    /**
     * @param array<string, string> $server
     */
    private function post(KernelBrowser $client, string $body, array $server = []): void
    {
        $client->request('POST', '/api/web/client-envelope', content: $body, server: $server + ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => 'TestBrowser/1']);
    }

    public function testWithoutADsnNothingLeavesAndTheErrorStaysInTheClientLog(): void
    {
        $client = $this->client(null);

        $this->post($client, $this->envelope());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->sent);
        self::assertTrue($this->logs->hasError('Frontend: TypeError: x is undefined forged line'));
        $record = $this->logs->getRecords()[0];
        self::assertSame('/chat/abc', $record->context['path']);
        self::assertSame('/app/b.js:2', $record->context['top_frame']);
    }

    public function testAnAnonymousVisitorCanReportAndTheEventIsForwardedSanitized(): void
    {
        $client = $this->client(self::DSN);

        $this->post($client, $this->envelope());

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->logs->hasWarning('Frontend: TypeError: x is undefined forged line'), 'below the Sentry handler: no duplicate');
        self::assertFalse($this->logs->hasError('Frontend: TypeError: x is undefined forged line'));

        self::assertCount(1, $this->sent);
        self::assertSame('https://tracker.example.com/api/7/envelope/', $this->sent[0]['url']);
        $body = (string) $this->sent[0]['options']['body'];
        [$header, $itemHeader, $payload] = explode("\n", $body);
        self::assertSame(self::DSN, json_decode($header, true)['dsn']);
        self::assertSame('event', json_decode($itemHeader, true)['type']);
        $event = json_decode($payload, true);
        self::assertSame('javascript', $event['platform']);
        self::assertSame('test', $event['environment']);
        self::assertArrayNotHasKey('user', $event);
        self::assertArrayNotHasKey('owner_id', $event['tags']);
        self::assertStringContainsString('sentry_key=publickey', implode(' ', $this->sent[0]['options']['headers']));
        self::assertStringNotContainsString('token=secret', $body);
    }

    public function testASignedInSessionAddsItsOwnerAndOnlyEventItemsAreForwarded(): void
    {
        $client = $this->client(self::DSN);
        $user = UserFactory::createOne();
        $client->loginUser($user);

        $this->post($client, $this->envelope([
            [['type' => 'session'], '{"sid":"x"}'],
            [['type' => 'client_report'], '{}'],
            [['type' => 'event'], (string) json_encode(ClientEventSanitizerTest::event())],
        ]));

        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->sent);
        $event = json_decode(explode("\n", (string) $this->sent[0]['options']['body'])[2], true);
        self::assertSame((string) $user->getId(), $event['tags']['owner_id']);
    }

    public function testAnUnreadableOrOversizedBodyIsDroppedQuietly(): void
    {
        $client = $this->client(self::DSN);

        $this->post($client, 'not an envelope');
        self::assertResponseStatusCodeSame(204);
        $this->post($client, str_repeat('a', 70000));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->sent);
    }

    public function testAnAnonymousVisitorIsLimitedByIp(): void
    {
        $client = $this->client(self::DSN, ip: '10.0.0.2');

        for ($i = 0; $i < 7; ++$i) {
            $this->post($client, $this->envelope());
            self::assertResponseStatusCodeSame(204);
        }

        self::assertCount(5, $this->sent, 'five a minute, the rest is dropped');
    }

    public function testASessionHasItsOwnLimiter(): void
    {
        $client = $this->client(self::DSN, ip: '10.0.0.3');
        $client->loginUser(UserFactory::createOne());

        for ($i = 0; $i < 7; ++$i) {
            $this->post($client, $this->envelope());
        }

        self::assertCount(7, $this->sent);
    }

    public function testADownTrackerStillAnswersNoContent(): void
    {
        $client = $this->client(self::DSN, trackerStatus: 500, ip: '10.0.0.4');

        $this->post($client, $this->envelope());

        self::assertResponseStatusCodeSame(204);
        self::assertCount(1, $this->sent);
    }

    public function testAnotherOriginIsRefused(): void
    {
        $client = $this->client(self::DSN, ip: '10.0.0.5');

        $this->post($client, $this->envelope(), ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sent);
    }
}
