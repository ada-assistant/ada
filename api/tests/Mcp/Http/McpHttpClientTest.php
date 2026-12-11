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

namespace App\Tests\Mcp\Http;

use App\Entity\McpConnector;
use App\Enum\McpAuthMode;
use App\Http\BlockedAddressException;
use App\Mcp\Http\McpHttpClient;
use App\Mcp\Http\McpHttpException;
use App\Mcp\McpTokenProvider;
use App\Mcp\OAuth\OAuthTokenClient;
use App\Repository\McpConnectorRepository;
use App\Tests\Double\RecordingLogger;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class McpHttpClientTest extends TestCase
{
    /**
     * @param list<MockResponse>                                $responses
     * @param list<array{string, string, array<string, mixed>}> $seen
     */
    private function client(McpConnector $connector, array $responses, array &$seen = [], ?McpTokenProvider $tokens = null, ?LoggerInterface $logger = null): McpHttpClient
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$responses, &$seen): MockResponse {
            $seen[] = [$method, $url, $options];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        return new McpHttpClient($connector, $http, $tokens ?? $this->provider(), $logger);
    }

    private function provider(): McpTokenProvider
    {
        return new McpTokenProvider($this->createStub(OAuthTokenClient::class), $this->createStub(McpConnectorRepository::class), $this->createStub(EntityManagerInterface::class), new MockClock());
    }

    private function request(): Request
    {
        return new Request('POST', 'https://mcp.example.test/mcp', ['Content-Type' => 'application/json'], '{"id":1}');
    }

    public function testItSendsTheConnectorHeadersAndTheBearerToken(): void
    {
        $connector = (new McpConnector())->setAuthMode(McpAuthMode::OAUTH_NOW)->setHeaders(['X-Api-Key' => 'k'])->setTokens('tok', null, null);
        $seen = [];

        $response = $this->client($connector, [new MockResponse('{"ok":true}', ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']])], $seen)->sendRequest($this->request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', (string) $response->getBody());
        $headers = implode("\n", $seen[0][2]['headers']);
        self::assertStringContainsString('X-Api-Key: k', $headers);
        self::assertStringContainsString('Authorization: Bearer tok', $headers);
        self::assertSame('{"id":1}', $seen[0][2]['body']);
    }

    public function testAnApiKeyHeaderCanCarryTheAuthorizationWithoutOauth(): void
    {
        $connector = (new McpConnector())->setAuthMode(McpAuthMode::NONE)->setHeaders(['Authorization' => 'Bearer static']);
        $seen = [];

        $this->client($connector, [new MockResponse('', ['http_code' => 202])], $seen)->sendRequest($this->request());

        self::assertStringContainsString('Authorization: Bearer static', implode("\n", $seen[0][2]['headers']));
    }

    public function testA401WithoutARefreshIsReportedAsAuthRequired(): void
    {
        $connector = (new McpConnector())->setAuthMode(McpAuthMode::OAUTH_NOW);

        try {
            $this->client($connector, [new MockResponse('', ['http_code' => 401])])->sendRequest($this->request());
            self::fail('A 401 must not pass as an empty answer.');
        } catch (McpHttpException $e) {
            self::assertTrue($e->isAuthRequired());
        }
    }

    public function testA401IsReplayedOnceWithTheRefreshedToken(): void
    {
        $connector = (new McpConnector())->setAuthMode(McpAuthMode::OAUTH_NOW)->setTokens('old', 'refresh', null);
        $tokens = new class($this->createStub(OAuthTokenClient::class), $this->createStub(McpConnectorRepository::class), $this->createStub(EntityManagerInterface::class), new MockClock()) extends McpTokenProvider {
            public function refresh(McpConnector $connector): bool
            {
                $connector->setTokens('new', 'refresh', null);

                return true;
            }
        };
        $seen = [];

        $response = $this->client($connector, [new MockResponse('', ['http_code' => 401]), new MockResponse('', ['http_code' => 202])], $seen, $tokens)->sendRequest($this->request());

        self::assertSame(202, $response->getStatusCode());
        self::assertCount(2, $seen);
        self::assertStringContainsString('Bearer new', implode("\n", $seen[1][2]['headers']));
    }

    public function testAnErrorStatusWithNoJsonBodyIsAnError(): void
    {
        try {
            $this->client(new McpConnector(), [new MockResponse('oops', ['http_code' => 502])])->sendRequest($this->request());
            self::fail('A 502 must be reported.');
        } catch (McpHttpException $e) {
            self::assertStringContainsString('HTTP 502', $e->getMessage());
            self::assertFalse($e->isAuthRequired());
        }
    }

    public function testAnUnusableStatusIsLoggedWithTheHostOnly(): void
    {
        $logger = new RecordingLogger();

        try {
            $this->client(new McpConnector(), [new MockResponse('oops', ['http_code' => 502])], logger: $logger)->sendRequest($this->request());
        } catch (McpHttpException) {
        }

        self::assertSame(502, $logger->records[0]['context']['status']);
        self::assertSame('mcp.example.test', $logger->records[0]['context']['host']);
        self::assertStringNotContainsString('/mcp', $logger->dump());
    }

    public function testAnUnreachableServerIsLoggedWithoutTheUrlInTheMessage(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => throw new TransportException('Could not resolve host for "https://mcp.example.test/mcp".'));
        $logger = new RecordingLogger();

        try {
            (new McpHttpClient(new McpConnector(), $http, $this->provider(), $logger))->sendRequest($this->request());
        } catch (McpHttpException) {
        }

        self::assertStringNotContainsString('https://mcp.example.test/mcp', $logger->dump());
        self::assertSame('mcp.example.test', $logger->records[0]['context']['host']);
    }

    public function testAJsonRpcErrorBodyIsLeftToTheTransport(): void
    {
        $response = $this->client(new McpConnector(), [new MockResponse('{"error":{}}', ['http_code' => 400, 'response_headers' => ['Content-Type' => 'application/json']])])->sendRequest($this->request());

        self::assertSame(400, $response->getStatusCode());
    }

    public function testARedirectIsNeverFollowed(): void
    {
        $this->expectException(McpHttpException::class);

        $this->client(new McpConnector(), [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://169.254.169.254/']])])->sendRequest($this->request());
    }

    public function testABlockedAddressNeverReachesTheNetwork(): void
    {
        $http = new NoPrivateNetworkHttpClient(new MockHttpClient(static fn (): MockResponse => throw new \LogicException('No request expected.')));
        $logger = new RecordingLogger();
        $client = new McpHttpClient(new McpConnector(), $http, $this->provider(), $logger);

        try {
            $client->sendRequest(new Request('POST', 'https://169.254.169.254/secret-path', [], '{"id":1}'));
            self::fail('A private address must be refused.');
        } catch (McpHttpException $e) {
            self::assertInstanceOf(BlockedAddressException::class, $e->getPrevious());
            self::assertStringNotContainsString('secret-path', $e->getPrevious()->getMessage());
            self::assertStringNotContainsString('secret-path', $logger->dump());
        }
    }
}
