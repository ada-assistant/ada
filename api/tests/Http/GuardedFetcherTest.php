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

namespace App\Tests\Http;

use App\Http\BlockedAddressException;
use App\Http\GuardedFetcher;
use App\Http\ResponseTooLargeException;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GuardedFetcherTest extends TestCase
{
    public function testItReturnsStatusAndBody(): void
    {
        $fetcher = $this->fetcher(new MockResponse('hello', ['http_code' => 200]));

        self::assertSame(['status' => 200, 'body' => 'hello'], $fetcher->get('https://1.1.1.1/a'));
    }

    public function testItRefusesABodyLargerThanItsCap(): void
    {
        $fetcher = $this->fetcher(new MockResponse(array_fill(0, 4, str_repeat('a', 1024 * 1024))));

        try {
            $fetcher->get('https://1.1.1.1/big', maxBytes: 2 * 1024 * 1024);
            self::fail('A body past the cap must be refused.');
        } catch (ResponseTooLargeException $e) {
            self::assertSame('The response is larger than 2 MB.', $e->getMessage());
        }
    }

    public function testItFollowsARedirectAndGuardsTheNextHop(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return 1 === \count($requested)
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://1.1.1.1/moved'])
                : new MockResponse('done');
        });

        $result = (new GuardedFetcher(new NoPrivateNetworkHttpClient($client)))->get('https://1.1.1.1/start');

        self::assertSame('done', $result['body']);
        self::assertSame(['https://1.1.1.1/start', 'https://1.1.1.1/moved'], $requested);
    }

    public function testItRefusesARedirectToAPrivateAddress(): void
    {
        $fetcher = $this->fetcher(new MockResponse('', ['http_code' => 301, 'redirect_url' => 'https://127.0.0.1/admin']));

        $this->expectException(BlockedAddressException::class);
        $this->expectExceptionMessage('private or reserved');

        $fetcher->get('https://1.1.1.1/start');
    }

    public function testItRefusesAPrivateStartingAddress(): void
    {
        $this->expectException(BlockedAddressException::class);

        $this->fetcher(new MockResponse('secret'))->get('http://192.168.1.10/basic.ics');
    }

    public function testItRefusesACarrierGradeNatAddressThatThePhpFilterLetsThrough(): void
    {
        $this->expectException(BlockedAddressException::class);

        $this->fetcher(new MockResponse('secret'))->get('http://100.64.0.1/feed.xml');
    }

    public function testTheBlockedExceptionDoesNotQuoteTheUrl(): void
    {
        try {
            $this->fetcher(new MockResponse('secret'))->get('http://192.168.1.10/token-abc123.ics');
            self::fail('A private address must be refused.');
        } catch (BlockedAddressException $e) {
            self::assertStringNotContainsString('token-abc123', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testABlockedRequestIsLoggedWithTheHostOnly(): void
    {
        $logger = new RecordingLogger();
        $fetcher = new GuardedFetcher(new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse('secret'))), $logger);

        try {
            $fetcher->get('http://192.168.1.10/token-abc123.ics');
        } catch (BlockedAddressException) {
        }

        self::assertSame('192.168.1.10', $logger->records[0]['context']['host']);
        self::assertStringNotContainsString('token-abc123', $logger->dump());
    }

    public function testItStopsFollowingAfterTheRedirectLimit(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => 302, 'redirect_url' => 'https://1.1.1.1/loop']);
        });

        $result = (new GuardedFetcher(new NoPrivateNetworkHttpClient($client)))->get('https://1.1.1.1/loop');

        self::assertSame(302, $result['status']);
        self::assertSame(4, $requests, 'the first request and three redirects');
    }

    public function testItRefusesANonHttpRedirectTarget(): void
    {
        $fetcher = $this->fetcher(new MockResponse('', ['http_code' => 302, 'redirect_url' => 'file:///etc/passwd']));

        $this->expectException(\Throwable::class);

        $fetcher->get('https://1.1.1.1/start');
    }

    public function testAPostIsRefusedOnAPrivateAddressAndNeverFollowsARedirect(): void
    {
        $this->expectException(BlockedAddressException::class);

        $this->fetcher(new MockResponse('secret'))->post('http://10.0.0.5/token', 'a=b');
    }

    public function testAPostDoesNotFollowARedirect(): void
    {
        $fetcher = $this->fetcher(new MockResponse('', ['http_code' => 307, 'redirect_url' => 'https://1.1.1.1/elsewhere']));

        self::assertSame(307, $fetcher->post('https://1.1.1.1/token', 'a=b')['status']);
    }

    private function fetcher(MockResponse $response): GuardedFetcher
    {
        return new GuardedFetcher(new NoPrivateNetworkHttpClient(new MockHttpClient($response)));
    }
}
