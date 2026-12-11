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

namespace App\Tests\Ai\Http;

use App\Ai\Http\AiHttpRetryStrategy;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;

final class AiHttpRetryStrategyTest extends TestCase
{
    /**
     * Builds a RetryableHttpClient with zero-delay retries for fast tests.
     *
     * @param list<int>|null $rateLimitDelaysMs
     */
    private function makeClient(MockHttpClient $http, int $maxRetries = 2, ?array $rateLimitDelaysMs = null): RetryableHttpClient
    {
        return new RetryableHttpClient($http, new AiHttpRetryStrategy([0, 0], $rateLimitDelaysMs), $maxRetries);
    }

    public function testNoRetryOnSuccess(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testRetryOn429ThenSuccess(): void
    {
        // 429 → wait → 200: one retry, request is made twice.
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testRetryOn429TwiceThenSuccess(): void
    {
        // 429 → 429 → 200: two retries, request is made three times.
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testThreeConsecutive429ReturnsLastWithoutThrowing(): void
    {
        // With maxRetries=2 (3 total attempts), three consecutive 429s cause the client to
        // return the last 429 intact. The platform layer (HttpStatusErrorHandlingTrait) is
        // responsible for converting it to a RateLimitExceededException.
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testRetryOn500ThenSuccess(): void
    {
        // 500 → wait → 200: gateway-side errors are now retried, not just 429.
        $http = new MockHttpClient([
            new MockResponse('Server Error', ['http_code' => 500]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testRetryOn504GatewayTimeoutThenSuccess(): void
    {
        // The Scaleway 504 Gateway Timeout case from the troubleshooting docs.
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 504]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testNoRetryOnNonMatchingStatus(): void
    {
        // 404 must NOT trigger a retry — it is never a transient failure.
        $http = new MockHttpClient([
            new MockResponse('Not Found', ['http_code' => 404]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testRetryOnTransportExceptionBeforeAnyChunkThenSuccess(): void
    {
        // A connection error before the response starts (e.g. DNS/reset — simulated via the
        // 'error' info key, which MockResponse turns into a pre-header TransportException) is
        // retried — it reaches the strategy before RetryableHttpClient hands off via passthru(),
        // so no token/byte has been emitted yet and replaying is safe.
        $http = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection reset by peer']),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http)->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testARateLimitIsRetriedLongerThanAServerError(): void
    {
        // four 429 then a 200: a per-minute limit needs more patience than the 2 retries of a 5xx
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http, maxRetries: 4, rateLimitDelaysMs: [0, 0, 0, 0])->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(5, $http->getRequestsCount());
    }

    public function testAServerErrorStaysCappedAtItsOwnRetriesWhateverTheClientAllows(): void
    {
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);

        $response = $this->makeClient($http, maxRetries: 4, rateLimitDelaysMs: [0, 0, 0, 0])->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(3, $http->getRequestsCount(), 'two retries, then the error reaches the caller');
    }

    public function testTheRateLimitScheduleIsWhatWaitsBetweenRetries(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<int> */
            public array $delays = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['delay'])) {
                    $this->delays[] = $context['delay'];
                }
            }
        };

        // 429 → 500 → 429 → 429 → 200, with distinct waits so each retry's schedule shows
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse('{"ok":true}', ['http_code' => 200]),
        ]);
        $client = new RetryableHttpClient($http, new AiHttpRetryStrategy([1, 2], [7, 9, 11]), 3, $logger);

        $response = $client->request('POST', 'https://api.example.com/v1/chat');

        self::assertSame(200, $response->getStatusCode());
        // the n-th retry takes the n-th wait of the schedule of what just failed
        self::assertSame([7, 2, 11], $logger->delays);
    }
}
