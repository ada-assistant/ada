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
use App\Entity\User;
use App\Enum\McpOAuthClientMode;
use App\Http\AppUrl;
use App\Mcp\OAuth\OAuthAuthorizer;
use App\Mcp\OAuth\OAuthClientRegistrar;
use App\Mcp\OAuth\OAuthDiscovery;
use App\Mcp\OAuth\OAuthException;
use App\Mcp\OAuth\OAuthTokenClient;
use App\Repository\McpConnectorRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

final class OAuthAuthorizerTest extends TestCase
{
    private const array METADATA = [
        'authorization_endpoint' => 'https://auth.test/authorize',
        'token_endpoint' => 'https://auth.test/token',
        'registration_endpoint' => 'https://auth.test/register',
        'resource' => 'https://cookbook.example.test/_mcp',
        'scopes' => ['mcp:read', 'mcp:write'],
    ];

    private function user(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function connector(User $owner, ?McpOAuthClientMode $mode = null): McpConnector
    {
        $connector = (new McpConnector())->setOwner($owner)->setUrl('https://cookbook.example.test/_mcp')->setOauthClientMode($mode);
        (new \ReflectionProperty(McpConnector::class, 'id'))->setValue($connector, 5);

        return $connector;
    }

    private function authorizer(McpConnector $stored, ?OAuthTokenClient $tokens = null, ?OAuthClientRegistrar $registrar = null): OAuthAuthorizer
    {
        $discovery = $this->createStub(OAuthDiscovery::class);
        $discovery->method('discover')->willReturn(self::METADATA);
        if (null === $registrar) {
            $registrar = $this->createStub(OAuthClientRegistrar::class);
            $registrar->method('obtainClient')->willReturn(['client_id' => 'dyn-1', 'client_secret' => null]);
        }
        $repository = $this->createStub(McpConnectorRepository::class);
        $repository->method('find')->willReturn($stored);
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext('', 'GET', 'ada.test', 'https'));

        return new OAuthAuthorizer($discovery, $registrar, $tokens ?? $this->createStub(OAuthTokenClient::class), $repository, new AppUrl($router), new ArrayAdapter());
    }

    /**
     * @return array<string, string>
     */
    private function query(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return $query;
    }

    public function testItBuildsAPkceAuthorizationUrlForARegisteredClient(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user);

        $url = $this->authorizer($connector)->begin($connector, $user, '/chat/abc');
        $query = $this->query($url);

        self::assertStringStartsWith('https://auth.test/authorize?', $url);
        self::assertSame('code', $query['response_type']);
        self::assertSame('dyn-1', $query['client_id']);
        self::assertSame('https://ada.test/api/web/connectors/oauth/callback', $query['redirect_uri']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame('https://cookbook.example.test/_mcp', $query['resource']);
        self::assertSame('mcp:read mcp:write', $query['scope']);
        self::assertSame(43, \strlen($query['code_challenge']));
        self::assertNotSame('', $query['state']);
        self::assertSame(McpOAuthClientMode::DYNAMIC, $connector->getOauthClientMode());
        self::assertSame('dyn-1', $connector->getOauthClientId());
    }

    public function testARegisteredClientIsReusedNotRegisteredAgain(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user, McpOAuthClientMode::DYNAMIC)->setOauthClientId('kept');
        $registrar = $this->createMock(OAuthClientRegistrar::class);
        $registrar->expects(self::never())->method('obtainClient');

        $url = $this->authorizer($connector, registrar: $registrar)->begin($connector, $user, null);

        self::assertSame('kept', $this->query($url)['client_id']);
    }

    public function testAManualClientIsRequiredToHaveAnId(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user, McpOAuthClientMode::MANUAL);

        try {
            $this->authorizer($connector)->begin($connector, $user, null);
            self::fail('A manual client with no id cannot sign in.');
        } catch (OAuthException $e) {
            self::assertSame('oauth_client_required', $e->errorCode);
        }
    }

    public function testTheCallbackTradesTheCodeAndHandsBackWhereToLand(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user);
        $tokens = $this->createMock(OAuthTokenClient::class);
        $authorizer = $this->authorizer($connector, $tokens);
        $state = $this->query($authorizer->begin($connector, $user, '/chat/abc'))['state'];
        $tokens->expects(self::once())->method('authorizationCode')->with($connector, 'the-code', self::callback(static fn (string $verifier): bool => '' !== $verifier), 'https://ada.test/api/web/connectors/oauth/callback');

        $done = $authorizer->complete($user, 'the-code', $state);

        self::assertSame($connector, $done['connector']);
        self::assertSame('/chat/abc', $done['return_to']);
    }

    public function testAStateWorksOnlyOnce(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user);
        $authorizer = $this->authorizer($connector);
        $state = $this->query($authorizer->begin($connector, $user, null))['state'];

        $authorizer->complete($user, 'code', $state);

        $this->expectException(OAuthException::class);
        $authorizer->complete($user, 'code', $state);
    }

    public function testAnotherUsersCannotCompleteTheFlow(): void
    {
        $owner = $this->user(1);
        $connector = $this->connector($owner);
        $authorizer = $this->authorizer($connector);
        $state = $this->query($authorizer->begin($connector, $owner, null))['state'];

        try {
            $authorizer->complete($this->user(2), 'code', $state);
            self::fail('The state belongs to the user who began it.');
        } catch (OAuthException $e) {
            self::assertSame('oauth_invalid_state', $e->errorCode);
        }
    }

    public function testAnUnknownStateIsRefused(): void
    {
        $user = $this->user(1);

        $this->expectException(OAuthException::class);

        $this->authorizer($this->connector($user))->complete($user, 'code', 'made-up');
    }

    public function testAbortBurnsTheStateAndNamesTheConnector(): void
    {
        $user = $this->user(1);
        $connector = $this->connector($user);
        $authorizer = $this->authorizer($connector);
        $state = $this->query($authorizer->begin($connector, $user, null))['state'];

        self::assertSame($connector, $authorizer->abort($user, $state));
        self::assertNull($authorizer->abort($user, $state));
    }
}
