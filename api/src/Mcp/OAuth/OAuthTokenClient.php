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
use App\Http\GuardedFetcher;
use Psr\Clock\ClockInterface;

/**
 * Calls a connector's token endpoint: trades an authorization code for tokens, and a refresh
 * token for a new access token.
 */
class OAuthTokenClient
{
    public function __construct(
        private readonly GuardedFetcher $fetcher,
        private readonly ClockInterface $clock,
    ) {
    }

    public function authorizationCode(McpConnector $connector, string $code, string $verifier, string $redirectUri): void
    {
        $this->request($connector, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ]);
    }

    public function refresh(McpConnector $connector): void
    {
        $this->request($connector, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $connector->getRefreshToken()]);
    }

    /**
     * @param array<string, string> $params
     */
    private function request(McpConnector $connector, array $params): void
    {
        $metadata = $connector->getOauthMetadata();
        $clientId = $connector->getOauthClientId();
        if (null === $metadata || null === $clientId) {
            throw new OAuthException('oauth_token_failed', 'The connector has no OAuth client.');
        }

        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];
        $params += ['client_id' => $clientId, 'resource' => $metadata['resource']];

        $secret = $connector->getOauthClientSecret();
        if (null !== $secret) {
            $methods = $metadata['auth_methods'] ?? [];
            if ([] !== $methods && !\in_array('client_secret_post', $methods, true) && \in_array('client_secret_basic', $methods, true)) {
                $headers['Authorization'] = 'Basic '.base64_encode(rawurlencode($clientId).':'.rawurlencode($secret));
                unset($params['client_id']);
            } else {
                $params['client_secret'] = $secret;
            }
        }

        try {
            $response = $this->fetcher->post($metadata['token_endpoint'], http_build_query($params), $headers);
        } catch (\Throwable $e) {
            throw new OAuthException('oauth_token_failed', 'The token endpoint is unreachable.', previous: $e);
        }

        $body = json_decode($response['body'], true);
        if ($response['status'] >= 300 || !\is_array($body) || !\is_string($body['access_token'] ?? null) || '' === $body['access_token']) {
            $error = \is_array($body) && \is_string($body['error'] ?? null) ? $body['error'] : 'HTTP '.$response['status'];

            throw new OAuthException('oauth_token_failed', \sprintf('The token endpoint refused the request: %s.', $error), 'invalid_grant' === $error);
        }

        $expiresIn = \is_int($body['expires_in'] ?? null) ? $body['expires_in'] : null;
        $connector->setTokens(
            $body['access_token'],
            // a refresh answer without a new refresh token means the old one stays valid
            \is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : $connector->getRefreshToken(),
            null === $expiresIn ? null : $this->clock->now()->modify('+'.$expiresIn.' seconds'),
        );
    }
}
