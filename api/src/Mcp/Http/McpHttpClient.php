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

namespace App\Mcp\Http;

use App\Entity\McpConnector;
use App\Http\BlockedAddressException;
use App\Http\UrlRedactor;
use App\Mcp\McpTokenProvider;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The PSR-18 client the SDK's HttpTransport sends through for one App\Entity\McpConnector. The SDK
 * itself ignores the HTTP status and cannot refresh a token, so this is where the connector's
 * address is checked against SSRF, its headers and a fresh Bearer token are added, a 401 triggers one
 * refresh and replay, and an unusable answer becomes an error instead of a silent timeout.
 *
 * Not a service: built per connection by App\Mcp\McpConnectionFactory. The response body is read
 * whole, so a streamed answer reaches the SDK once the server has closed it.
 */
final class McpHttpClient implements ClientInterface
{
    private const int CONNECT_TIMEOUT = 15;
    private const int MAX_DURATION = 60;

    public function __construct(
        private readonly McpConnector $connector,
        private readonly HttpClientInterface $http,
        private readonly McpTokenProvider $tokens,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $response = $this->send($request);

        if (401 === $response->getStatusCode() && $this->connector->getAuthMode()->usesOAuth()) {
            $refreshed = $this->tokens->refresh($this->connector);
            $this->logger?->info('An MCP connector answered 401.', ['connector_id' => $this->connector->getId(), 'host' => UrlRedactor::host((string) $request->getUri()), 'token_refreshed' => $refreshed]);
            if ($refreshed) {
                $response = $this->send($request);
            }
        }

        $status = $response->getStatusCode();
        if (401 === $status) {
            $this->logger?->warning('An MCP connector requires authentication.', ['connector_id' => $this->connector->getId(), 'host' => UrlRedactor::host((string) $request->getUri()), 'auth_mode' => $this->connector->getAuthMode()->value]);

            throw new McpHttpException('The server requires authentication.', true);
        }

        $isJson = str_contains(strtolower($response->getHeaderLine('Content-Type')), 'application/json');
        // a JSON-RPC error body travels with a 4xx/5xx: the transport knows how to read it
        if ($status >= 300 && !($status >= 400 && $isJson)) {
            $this->logger?->warning('An MCP connector answered with an unusable status.', ['connector_id' => $this->connector->getId(), 'host' => UrlRedactor::host((string) $request->getUri()), 'status' => $status]);

            throw new McpHttpException(\sprintf('The server answered HTTP %d.', $status));
        }

        return $response;
    }

    private function send(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();

        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        foreach ($this->connector->getHeaders() as $name => $value) {
            $headers[$name] = $value;
        }
        $token = $this->tokens->accessToken($this->connector);
        if (null !== $token) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        try {
            $response = $this->http->request($request->getMethod(), $url, [
                'headers' => $headers,
                'body' => (string) $request->getBody(),
                'timeout' => self::CONNECT_TIMEOUT,
                'max_duration' => self::MAX_DURATION,
                'max_redirects' => 0,
            ]);

            return new Response($response->getStatusCode(), $response->getHeaders(false), $response->getContent(false));
        } catch (\Throwable $e) {
            if (null !== $blocked = BlockedAddressException::from($e)) {
                $this->logger?->warning('An MCP connector address was blocked as a private or reserved address.', ['connector_id' => $this->connector->getId(), 'host' => UrlRedactor::host($url)]);

                throw new McpHttpException('The address is blocked.', false, $blocked);
            }

            // not attached: the message quotes the connector URL, which is a secret
            $this->logger?->warning('An MCP connector is unreachable.', [
                'connector_id' => $this->connector->getId(),
                'host' => UrlRedactor::host($url),
                'error_class' => $e::class,
                'error' => UrlRedactor::scrub($e->getMessage(), $url),
            ]);

            throw new McpHttpException('The server is unreachable.', false, $e);
        }
    }
}
