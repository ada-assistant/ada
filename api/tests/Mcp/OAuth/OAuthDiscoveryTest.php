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

namespace App\Tests\Mcp\OAuth;

use App\Http\GuardedFetcher;
use App\Mcp\OAuth\OAuthDiscovery;
use App\Mcp\OAuth\OAuthException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OAuthDiscoveryTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>|int> $routes    url => JSON document, or a bare status
     * @param list<string>                            $requested
     */
    private function discovery(array $routes, array &$requested = [], ?string $challengeHeader = null): OAuthDiscovery
    {
        $http = new MockHttpClient(static function (string $method, string $url) use ($routes, $challengeHeader, &$requested): MockResponse {
            $requested[] = $method.' '.$url;
            if ('POST' === $method) {
                return new MockResponse('', ['http_code' => 401, 'response_headers' => null === $challengeHeader ? [] : ['WWW-Authenticate' => $challengeHeader]]);
            }
            $route = $routes[$url] ?? 404;

            return \is_int($route) ? new MockResponse('', ['http_code' => $route]) : new MockResponse(json_encode($route, \JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });

        return new OAuthDiscovery(new GuardedFetcher($http));
    }

    /**
     * @return array<string, mixed>
     */
    private static function server(string $origin = 'https://auth.example.test'): array
    {
        return [
            'issuer' => $origin,
            'authorization_endpoint' => $origin.'/authorize',
            'token_endpoint' => $origin.'/token',
            'registration_endpoint' => $origin.'/register',
            'code_challenge_methods_supported' => ['S256'],
        ];
    }

    public function testItFollowsTheProtectedResourceMetadataToTheAuthorizationServer(): void
    {
        $discovery = $this->discovery([
            'https://cookbook.example.test/.well-known/oauth-protected-resource/_mcp' => ['resource' => 'https://cookbook.example.test/_mcp', 'authorization_servers' => ['https://auth.example.test'], 'scopes_supported' => ['mcp:read', 'mcp:write']],
            'https://auth.example.test/.well-known/oauth-authorization-server' => self::server(),
        ]);

        $metadata = $discovery->discover('https://cookbook.example.test/_mcp');

        self::assertSame('https://auth.example.test/authorize', $metadata['authorization_endpoint']);
        self::assertSame('https://auth.example.test/token', $metadata['token_endpoint']);
        self::assertSame('https://auth.example.test/register', $metadata['registration_endpoint']);
        self::assertSame('https://cookbook.example.test/_mcp', $metadata['resource']);
        self::assertSame(['mcp:read', 'mcp:write'], $metadata['scopes']);
    }

    public function testTheChallengeHintComesFirst(): void
    {
        $requested = [];
        $discovery = $this->discovery([
            'https://cookbook.example.test/custom/prm.json' => ['authorization_servers' => ['https://auth.example.test']],
            'https://auth.example.test/.well-known/oauth-authorization-server' => self::server(),
        ], $requested, 'Bearer resource_metadata="https://cookbook.example.test/custom/prm.json"');

        $discovery->discover('https://cookbook.example.test/_mcp');

        self::assertSame('POST https://cookbook.example.test/_mcp', $requested[0]);
        self::assertSame('GET https://cookbook.example.test/custom/prm.json', $requested[1]);
    }

    public function testAServerWithoutResourceMetadataIsItsOwnAuthorizationServer(): void
    {
        $discovery = $this->discovery(['https://cookbook.example.test/.well-known/oauth-authorization-server' => self::server('https://cookbook.example.test')]);

        self::assertSame('https://cookbook.example.test/authorize', $discovery->discover('https://cookbook.example.test/_mcp')['authorization_endpoint']);
    }

    public function testItFallsBackToOpenIdConfigurationAndKeepsATenantPath(): void
    {
        $discovery = $this->discovery([
            'https://cookbook.example.test/.well-known/oauth-protected-resource' => ['authorization_servers' => ['https://idp.example.test/tenant1']],
            'https://idp.example.test/tenant1/.well-known/openid-configuration' => self::server('https://idp.example.test/tenant1'),
        ]);

        self::assertSame('https://idp.example.test/tenant1/authorize', $discovery->discover('https://cookbook.example.test')['authorization_endpoint']);
    }

    public function testAServerThatCannotDoPkceIsRefused(): void
    {
        $discovery = $this->discovery(['https://cookbook.example.test/.well-known/oauth-authorization-server' => ['code_challenge_methods_supported' => ['plain']] + self::server('https://cookbook.example.test')]);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('PKCE');

        $discovery->discover('https://cookbook.example.test/_mcp');
    }

    public function testAnEndpointOverPlainHttpIsRefused(): void
    {
        $server = ['token_endpoint' => 'http://cookbook.example.test/token'] + self::server('https://cookbook.example.test');
        $discovery = $this->discovery(['https://cookbook.example.test/.well-known/oauth-authorization-server' => $server]);

        $this->expectException(OAuthException::class);

        $discovery->discover('https://cookbook.example.test/_mcp');
    }

    public function testNothingToDiscoverIsAnError(): void
    {
        try {
            $this->discovery([])->discover('https://cookbook.example.test/_mcp');
            self::fail('A server with no metadata cannot be signed in to.');
        } catch (OAuthException $e) {
            self::assertSame('oauth_discovery_failed', $e->errorCode);
        }
    }
}
