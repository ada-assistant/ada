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

use App\Entity\McpConnector;
use App\Http\GuardedFetcher;
use App\Mcp\OAuth\OAuthException;
use App\Mcp\OAuth\OAuthTokenClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OAuthTokenClientTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function connector(array $extra = []): McpConnector
    {
        return (new McpConnector())
            ->setOauthClientId('client-1')
            ->setOauthMetadata($extra + ['authorization_endpoint' => 'https://a.test/authorize', 'token_endpoint' => 'https://a.test/token', 'resource' => 'https://cookbook.example.test/_mcp']);
    }

    /**
     * @param array<string, mixed>|null $sent
     */
    private function client(MockResponse $response, ?array &$sent = null): OAuthTokenClient
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($response, &$sent): MockResponse {
            parse_str($options['body'], $body);
            $sent = ['url' => $url, 'body' => $body, 'headers' => implode("\n", $options['headers'])];

            return $response;
        });

        return new OAuthTokenClient(new GuardedFetcher($http), new MockClock('2026-10-09 10:00:00'));
    }

    public function testItTradesAnAuthorizationCodeForTokens(): void
    {
        $sent = null;
        $connector = $this->connector();

        $this->client(new MockResponse('{"access_token":"at","refresh_token":"rt","expires_in":3600}'), $sent)->authorizationCode($connector, 'the-code', 'the-verifier', 'https://ada.test/cb');

        self::assertSame('at', $connector->getAccessToken());
        self::assertSame('rt', $connector->getRefreshToken());
        self::assertSame('2026-10-09 11:00:00', $connector->getTokenExpiresAt()?->format('Y-m-d H:i:s'));
        self::assertSame('https://a.test/token', $sent['url']);
        self::assertSame('authorization_code', $sent['body']['grant_type']);
        self::assertSame('the-verifier', $sent['body']['code_verifier']);
        self::assertSame('client-1', $sent['body']['client_id']);
        self::assertSame('https://cookbook.example.test/_mcp', $sent['body']['resource']);
    }

    public function testARefreshKeepsTheOldRefreshTokenWhenTheServerDoesNotRotateIt(): void
    {
        $connector = $this->connector()->setTokens('old', 'rt', null);

        $this->client(new MockResponse('{"access_token":"new"}'))->refresh($connector);

        self::assertSame('new', $connector->getAccessToken());
        self::assertSame('rt', $connector->getRefreshToken());
        self::assertNull($connector->getTokenExpiresAt());
    }

    public function testAClientSecretTravelsInTheBodyByDefault(): void
    {
        $sent = null;
        $connector = $this->connector()->setOauthClientSecret('s3cret');

        $this->client(new MockResponse('{"access_token":"at"}'), $sent)->authorizationCode($connector, 'c', 'v', 'https://ada.test/cb');

        self::assertSame('s3cret', $sent['body']['client_secret']);
    }

    public function testBasicAuthIsUsedWhenThatIsTheOnlyMethodTheServerOffers(): void
    {
        $sent = null;
        $connector = $this->connector(['auth_methods' => ['client_secret_basic']])->setOauthClientSecret('s3cret');

        $this->client(new MockResponse('{"access_token":"at"}'), $sent)->authorizationCode($connector, 'c', 'v', 'https://ada.test/cb');

        self::assertStringContainsString('Authorization: Basic '.base64_encode('client-1:s3cret'), $sent['headers']);
        self::assertArrayNotHasKey('client_secret', $sent['body']);
        self::assertArrayNotHasKey('client_id', $sent['body']);
    }

    public function testInvalidGrantIsFlaggedSoTheUserIsSignedOut(): void
    {
        try {
            $this->client(new MockResponse('{"error":"invalid_grant"}', ['http_code' => 400]))->refresh($this->connector()->setTokens('a', 'r', null));
            self::fail('A refused refresh token must be reported.');
        } catch (OAuthException $e) {
            self::assertTrue($e->isInvalidGrant());
        }
    }

    public function testAnotherRefusalIsNotFinal(): void
    {
        try {
            $this->client(new MockResponse('', ['http_code' => 503]))->refresh($this->connector()->setTokens('a', 'r', null));
            self::fail('A failure must be reported.');
        } catch (OAuthException $e) {
            self::assertFalse($e->isInvalidGrant());
        }
    }

    public function testAConnectorWithoutAClientCannotCallTheTokenEndpoint(): void
    {
        $this->expectException(OAuthException::class);

        $this->client(new MockResponse(''))->refresh(new McpConnector());
    }
}
