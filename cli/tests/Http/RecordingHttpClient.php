<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Http;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Wraps a {@see MockHttpClient} to capture the options {@see \Ada\Cli\Http\ApiClient} passes to
 * `withOptions()` — MockHttpClient itself ignores TLS options, so this is the only way to assert
 * `insecure` actually reaches the transport.
 */
final class RecordingHttpClient implements HttpClientInterface
{
    /** @var array<string, mixed> */
    public array $lastOptions = [];

    public function __construct(private MockHttpClient $inner)
    {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        // mutates $this and returns it, unlike a real HttpClientInterface's immutable clone — the
        // test asserting on the original $recorder instance is the whole point of this double.
        $this->lastOptions = $options;
        $this->inner = $this->inner->withOptions($options);

        return $this;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }
}
