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

namespace App\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * GET (or a single POST) on a user-supplied URL through the public-network client, which refuses
 * private and reserved addresses on every hop. A refusal surfaces as a BlockedAddressException.
 */
final readonly class GuardedFetcher
{
    private const int MAX_REDIRECTS = 3;

    // a feed, a calendar or a metadata document: far above the largest real one, far below the memory limit
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        #[Target('publicClient')] private HttpClientInterface $publicClient,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string} a body past `$maxBytes` is a ResponseTooLargeException
     */
    public function get(string $url, array $headers = [], int $maxDuration = 20, int $maxBytes = self::MAX_BYTES): array
    {
        try {
            $response = $this->publicClient->request('GET', $url, [
                'headers' => $headers,
                'timeout' => 10,
                'max_duration' => $maxDuration,
                'max_redirects' => self::MAX_REDIRECTS,
            ]);

            return ['status' => $response->getStatusCode(), 'body' => $this->body($response, $maxBytes)];
        } catch (\Throwable $e) {
            throw $this->translate($e, $url);
        }
    }

    /**
     * A single POST, no redirect followed (the body would be replayed on the next hop).
     *
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string, headers: array<string, list<string>>}
     */
    public function post(string $url, string $body, array $headers = []): array
    {
        try {
            $response = $this->publicClient->request('POST', $url, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => 10,
                'max_duration' => 20,
                'max_redirects' => 0,
            ]);

            return ['status' => $response->getStatusCode(), 'body' => $this->body($response, self::MAX_BYTES), 'headers' => $response->getHeaders(false)];
        } catch (\Throwable $e) {
            throw $this->translate($e, $url);
        }
    }

    private function body(ResponseInterface $response, int $maxBytes): string
    {
        [$body, $cut] = BoundedBody::read($this->publicClient, $response, $maxBytes);

        return $cut ? throw new ResponseTooLargeException($maxBytes) : $body;
    }

    private function translate(\Throwable $e, string $url): \Throwable
    {
        $blocked = BlockedAddressException::from($e);
        if (null === $blocked) {
            return $e;
        }

        // a security event: someone (or a redirect, or DNS) pointed Ada at an internal address
        $this->logger?->warning('An outbound request to a private or reserved address was blocked.', ['host' => UrlRedactor::host($url)]);

        return $blocked;
    }
}
