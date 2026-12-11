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

namespace App\Tests\Mcp;

use App\Http\GuardedFetcher;
use App\Http\SourceFetchException;
use App\Mcp\McpProbe;
use App\Mcp\OAuth\OAuthDiscovery;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class McpProbeTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $documents GET url => JSON
     */
    private function probe(MockResponse $initialize, array $documents = []): McpProbe
    {
        $http = new MockHttpClient(static function (string $method, string $url) use ($initialize, $documents): MockResponse {
            if ('POST' === $method) {
                return $initialize;
            }

            return isset($documents[$url]) ? new MockResponse(json_encode($documents[$url], \JSON_THROW_ON_ERROR)) : new MockResponse('', ['http_code' => 404]);
        });

        return new McpProbe(new OAuthDiscovery(new GuardedFetcher($http)));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function authServer(bool $registration): array
    {
        return [
            'https://mcp.example.test/.well-known/oauth-authorization-server' => ['authorization_endpoint' => 'https://mcp.example.test/a', 'token_endpoint' => 'https://mcp.example.test/t'] + ($registration ? ['registration_endpoint' => 'https://mcp.example.test/r'] : []),
        ];
    }

    public function testA401WithAnAuthorizationServerThatRegistersClientsIsDynamic(): void
    {
        self::assertSame(['auth' => 'oauth', 'registration' => 'dynamic'], $this->probe(new MockResponse('', ['http_code' => 401]), self::authServer(true))->detect('https://mcp.example.test/mcp'));
    }

    public function testA401WithoutARegistrationEndpointNeedsAManualClient(): void
    {
        self::assertSame(['auth' => 'oauth', 'registration' => 'manual'], $this->probe(new MockResponse('', ['http_code' => 401]), self::authServer(false))->detect('https://mcp.example.test/mcp'));
    }

    public function testA401ThatCannotBeDiscoveredStillMeansOauth(): void
    {
        self::assertSame(['auth' => 'oauth', 'registration' => null], $this->probe(new MockResponse('', ['http_code' => 401]))->detect('https://mcp.example.test/mcp'));
    }

    public function testAnAnsweredInitializeMeansNoAuthentication(): void
    {
        self::assertSame(['auth' => 'none', 'registration' => null], $this->probe(new MockResponse('{"result":{}}'))->detect('https://mcp.example.test/mcp'));
    }

    public function testAnotherErrorIsReportedWithItsStatus(): void
    {
        try {
            $this->probe(new MockResponse('', ['http_code' => 404]))->detect('https://mcp.example.test/mcp');
            self::fail('A 404 is not an MCP endpoint.');
        } catch (SourceFetchException $e) {
            self::assertSame('HTTP 404', $e->getReason());
        }
    }
}
