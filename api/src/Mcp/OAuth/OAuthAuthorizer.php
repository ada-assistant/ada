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

namespace App\Mcp\OAuth;

use App\Entity\McpConnector;
use App\Entity\User;
use App\Enum\McpOAuthClientMode;
use App\Http\AppUrl;
use App\Repository\McpConnectorRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The authorization code flow with PKCE (OAuth 2.1) for one connector: begin() builds the URL the
 * user is sent to, complete() trades what comes back for tokens. The `state` is the only thing
 * tying the callback to the user and connector that began it — random, single use, short lived.
 */
class OAuthAuthorizer
{
    public const string CALLBACK_PATH = '/api/web/connectors/oauth/callback';

    private const int STATE_TTL = 600;

    public function __construct(
        private readonly OAuthDiscovery $discovery,
        private readonly OAuthClientRegistrar $registrar,
        private readonly OAuthTokenClient $tokens,
        private readonly McpConnectorRepository $connectors,
        private readonly AppUrl $appUrl,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function begin(McpConnector $connector, User $user, ?string $returnTo): string
    {
        $metadata = $this->discovery->discover((string) $connector->getUrl());
        $connector->setOauthMetadata($metadata);
        $redirectUri = $this->appUrl->absolute(self::CALLBACK_PATH);

        if (McpOAuthClientMode::MANUAL === $connector->getOauthClientMode()) {
            if (null === $connector->getOauthClientId()) {
                $this->logger?->warning('A connector sign-in was refused: its manual OAuth client has no client id.', ['connector_id' => $connector->getId()]);

                throw new OAuthException('oauth_client_required');
            }
        } else {
            // a client registered earlier stays valid unless the redirect URI moved: signing out clears it
            if (null === $connector->getOauthClientId()) {
                $client = $this->registrar->obtainClient($metadata, $redirectUri);
                $connector->setOauthClientMode(McpOAuthClientMode::DYNAMIC)->setOauthClientId($client['client_id'])->setOauthClientSecret($client['client_secret']);
            }
        }

        $verifier = $this->random();
        $state = $this->random();
        $item = $this->cache->getItem($this->key($state));
        $item->set(['connector' => $connector->getId(), 'user' => $user->getId(), 'verifier' => $verifier, 'return_to' => $returnTo])->expiresAfter(self::STATE_TTL);
        $this->cache->save($item);

        $query = [
            'response_type' => 'code',
            'client_id' => (string) $connector->getOauthClientId(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $metadata['resource'],
        ];
        if ([] !== ($metadata['scopes'] ?? [])) {
            $query['scope'] = implode(' ', $metadata['scopes']);
        }

        $endpoint = $metadata['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * @return array{connector: McpConnector, return_to: ?string}
     */
    public function complete(User $user, string $code, string $state): array
    {
        $pending = $this->consume($state);
        if (null === $pending || $pending['user'] !== $user->getId() || '' === $code) {
            // an unknown, expired or foreign state: a stale tab, or someone replaying a callback
            $this->logger?->warning('An OAuth callback was refused: invalid, expired or foreign state.', ['owner_id' => $user->getId(), 'state_found' => null !== $pending, 'has_code' => '' !== $code]);

            throw new OAuthException('oauth_invalid_state');
        }

        $connector = $this->connectors->find($pending['connector']);
        if (null === $connector || $connector->getOwner() !== $user) {
            $this->logger?->warning('An OAuth callback was refused: the connector is gone or not the user\'s.', ['owner_id' => $user->getId(), 'connector_id' => $pending['connector']]);

            throw new OAuthException('oauth_invalid_state');
        }

        $this->tokens->authorizationCode($connector, $code, $pending['verifier'], $this->appUrl->absolute(self::CALLBACK_PATH));

        return ['connector' => $connector, 'return_to' => $pending['return_to']];
    }

    /** the authorization server refused (or the user declined): the state is burnt, and the connector it belonged to is named */
    public function abort(User $user, string $state): ?McpConnector
    {
        $pending = $this->consume($state);
        if (null === $pending || $pending['user'] !== $user->getId()) {
            return null;
        }

        $connector = $this->connectors->find($pending['connector']);

        return $connector?->getOwner() === $user ? $connector : null;
    }

    /**
     * @return array{connector: int, user: int, verifier: string, return_to: ?string}|null
     */
    private function consume(string $state): ?array
    {
        if ('' === $state) {
            return null;
        }

        $item = $this->cache->getItem($this->key($state));
        if (!$item->isHit()) {
            return null;
        }
        $this->cache->deleteItem($this->key($state));

        $value = $item->get();

        return \is_array($value) ? $value : null;
    }

    private function key(string $state): string
    {
        return 'mcp_oauth.'.hash('sha256', $state);
    }

    private function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
