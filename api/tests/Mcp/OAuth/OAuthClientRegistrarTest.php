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
use App\Mcp\OAuth\OAuthClientRegistrar;
use App\Mcp\OAuth\OAuthException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OAuthClientRegistrarTest extends TestCase
{
    private const array METADATA = ['authorization_endpoint' => 'https://a.test/authorize', 'token_endpoint' => 'https://a.test/token', 'resource' => 'https://cookbook.example.test/_mcp', 'registration_endpoint' => 'https://a.test/register'];

    /**
     * @param array<string, mixed>|null $sent
     */
    private function registrar(MockResponse $response, ?array &$sent = null): OAuthClientRegistrar
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($response, &$sent): MockResponse {
            $sent = json_decode($options['body'], true);

            return $response;
        });

        return new OAuthClientRegistrar(new GuardedFetcher($http));
    }

    public function testItRegistersAPublicClientWithTheRedirectUri(): void
    {
        $sent = null;
        $client = $this->registrar(new MockResponse('{"client_id":"abc"}', ['http_code' => 201]), $sent)->obtainClient(self::METADATA, 'https://ada.test/cb');

        self::assertSame(['client_id' => 'abc', 'client_secret' => null], $client);
        self::assertSame(['https://ada.test/cb'], $sent['redirect_uris']);
        self::assertSame('none', $sent['token_endpoint_auth_method']);
    }

    public function testASecretIssuedByTheServerIsKept(): void
    {
        $client = $this->registrar(new MockResponse('{"client_id":"abc","client_secret":"s3"}', ['http_code' => 201]))->obtainClient(self::METADATA, 'https://ada.test/cb');

        self::assertSame('s3', $client['client_secret']);
    }

    public function testNoRegistrationEndpointMeansTheUserMustBringAClient(): void
    {
        $metadata = self::METADATA;
        unset($metadata['registration_endpoint']);

        try {
            $this->registrar(new MockResponse(''))->obtainClient($metadata, 'https://ada.test/cb');
            self::fail('There is nowhere to register.');
        } catch (OAuthException $e) {
            self::assertSame('oauth_registration_unavailable', $e->errorCode);
        }
    }

    public function testARefusedRegistrationIsReported(): void
    {
        try {
            $this->registrar(new MockResponse('{"error":"invalid_redirect_uri"}', ['http_code' => 400]))->obtainClient(self::METADATA, 'https://ada.test/cb');
            self::fail('A refusal must be reported.');
        } catch (OAuthException $e) {
            self::assertSame('oauth_registration_failed', $e->errorCode);
        }
    }
}
