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
use App\Http\UrlRedactor;
use Psr\Log\LoggerInterface;

/**
 * Finds where an MCP server's users sign in, following the MCP authorization spec: the protected
 * resource metadata (RFC 9728, from the 401's `WWW-Authenticate` or the well-known paths), then the
 * authorization server metadata (RFC 8414, or OpenID Connect discovery). Every fetch goes through
 * App\Http\GuardedFetcher, so a discovery document cannot point Ada at a private address.
 *
 * @phpstan-import-type OAuthMetadata from McpConnector
 */
class OAuthDiscovery
{
    public function __construct(private readonly GuardedFetcher $fetcher, private readonly ?LoggerInterface $logger = null)
    {
    }

    /**
     * An `initialize` sent with no credentials: a server that wants OAuth answers 401, and may say
     * where its resource metadata lives.
     *
     * @return array{status: int, resourceMetadata: ?string}
     */
    public function challenge(string $url): array
    {
        $initialize = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'ada', 'version' => '1.0']],
        ], \JSON_THROW_ON_ERROR);

        $response = $this->fetcher->post($url, $initialize, ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream']);

        $header = implode(',', $response['headers']['www-authenticate'] ?? []);
        $hint = 1 === preg_match('/resource_metadata="([^"]+)"/', $header, $m) ? $m[1] : null;

        return ['status' => $response['status'], 'resourceMetadata' => $hint];
    }

    /**
     * @return OAuthMetadata
     */
    public function discover(string $mcpUrl, ?string $resourceMetadataUrl = null): array
    {
        $parts = parse_url($mcpUrl);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new OAuthException('oauth_discovery_failed', 'The MCP URL is not valid.');
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = rtrim($parts['path'] ?? '', '/');
        $resource = $origin.$path;

        if (null === $resourceMetadataUrl) {
            try {
                $resourceMetadataUrl = $this->challenge($mcpUrl)['resourceMetadata'];
            } catch (\Throwable $e) {
                $this->logger?->info('The OAuth challenge of an MCP server failed; falling back on well-known paths.', ['host' => UrlRedactor::host($mcpUrl), 'error_class' => $e::class]);
                $resourceMetadataUrl = null;
            }
        }

        $issuer = null;
        $scopes = [];
        $candidates = array_values(array_filter([
            $resourceMetadataUrl,
            '' !== $path ? $origin.'/.well-known/oauth-protected-resource'.$path : null,
            $origin.'/.well-known/oauth-protected-resource',
        ]));
        foreach ($candidates as $candidate) {
            $document = $this->json($candidate);
            if (\is_array($document) && \is_string($document['authorization_servers'][0] ?? null)) {
                $issuer = rtrim($document['authorization_servers'][0], '/');
                $scopes = array_values(array_filter($document['scopes_supported'] ?? [], \is_string(...)));
                $resource = \is_string($document['resource'] ?? null) ? $document['resource'] : $resource;

                break;
            }
        }

        // a server that predates resource metadata is its own authorization server
        $server = $this->authorizationServer($issuer ?? $origin);

        $metadata = [
            'issuer' => $server['issuer'] ?? $issuer ?? $origin,
            'authorization_endpoint' => $server['authorization_endpoint'],
            'token_endpoint' => $server['token_endpoint'],
            'resource' => $resource,
        ];
        foreach (['registration_endpoint', 'revocation_endpoint'] as $key) {
            if (\is_string($server[$key] ?? null) && str_starts_with($server[$key], 'https://')) {
                $metadata[$key] = $server[$key];
            }
        }
        if (\is_array($server['token_endpoint_auth_methods_supported'] ?? null)) {
            $metadata['auth_methods'] = array_values(array_filter($server['token_endpoint_auth_methods_supported'], \is_string(...)));
        }
        if ([] !== $scopes) {
            $metadata['scopes'] = $scopes;
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizationServer(string $issuer): array
    {
        $parts = parse_url($issuer);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = rtrim($parts['path'] ?? '', '/');

        $candidates = '' === $path
            ? [$origin.'/.well-known/oauth-authorization-server', $origin.'/.well-known/openid-configuration']
            : [$origin.'/.well-known/oauth-authorization-server'.$path, $origin.'/.well-known/openid-configuration'.$path, $origin.$path.'/.well-known/openid-configuration'];

        foreach ($candidates as $candidate) {
            $document = $this->json($candidate);
            if (!\is_array($document)) {
                continue;
            }

            foreach (['authorization_endpoint', 'token_endpoint'] as $key) {
                if (!\is_string($document[$key] ?? null) || !str_starts_with($document[$key], 'https://')) {
                    throw new OAuthException('oauth_discovery_failed', \sprintf('The authorization server has no https "%s".', $key));
                }
            }
            // OAuth 2.1 for public clients: a server that lists its methods without S256 cannot be used
            $methods = $document['code_challenge_methods_supported'] ?? null;
            if (\is_array($methods) && !\in_array('S256', $methods, true)) {
                throw new OAuthException('oauth_discovery_failed', 'The authorization server does not support PKCE (S256).');
            }

            return $document;
        }

        throw new OAuthException('oauth_discovery_failed', 'No authorization server metadata found.');
    }

    private function json(string $url): mixed
    {
        try {
            $response = $this->fetcher->get($url, ['Accept' => 'application/json']);
        } catch (\Throwable $e) {
            $this->logger?->debug('An OAuth metadata document could not be fetched.', ['host' => UrlRedactor::host($url), 'error_class' => $e::class]);

            return null;
        }

        return 200 === $response['status'] ? json_decode($response['body'], true) : null;
    }
}
