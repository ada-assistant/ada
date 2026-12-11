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

/**
 * Dynamic client registration (RFC 7591): Ada introduces itself to an authorization server as a
 * public client the first time a connector signs in.
 *
 * @phpstan-import-type OAuthMetadata from McpConnector
 */
class OAuthClientRegistrar
{
    public function __construct(private readonly GuardedFetcher $fetcher)
    {
    }

    /**
     * @param OAuthMetadata $metadata
     *
     * @return array{client_id: string, client_secret: ?string}
     */
    public function obtainClient(array $metadata, string $redirectUri): array
    {
        $endpoint = $metadata['registration_endpoint'] ?? null;
        if (null === $endpoint) {
            throw new OAuthException('oauth_registration_unavailable');
        }

        try {
            $response = $this->fetcher->post($endpoint, json_encode([
                'client_name' => 'Ada',
                'redirect_uris' => [$redirectUri],
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
            ], \JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', 'Accept' => 'application/json']);
        } catch (\Throwable $e) {
            throw new OAuthException('oauth_registration_failed', 'The registration endpoint is unreachable.', previous: $e);
        }

        $body = json_decode($response['body'], true);
        if ($response['status'] >= 300 || !\is_array($body) || !\is_string($body['client_id'] ?? null) || '' === $body['client_id']) {
            throw new OAuthException('oauth_registration_failed', \sprintf('The registration endpoint answered HTTP %d.', $response['status']));
        }

        return ['client_id' => $body['client_id'], 'client_secret' => \is_string($body['client_secret'] ?? null) && '' !== $body['client_secret'] ? $body['client_secret'] : null];
    }
}
