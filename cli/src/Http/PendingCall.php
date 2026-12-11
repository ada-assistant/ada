<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A request in flight that a UI tick asks about, instead of blocking the screen until the server
 * answers (a compaction is one utility-model call: seconds). It reads the response the way ApiClient
 * reads every other: a revoked session, a problem body or a failure throws from poll().
 */
final class PendingCall
{
    /**
     * @param \Closure(ResponseInterface): array<string, mixed> $read
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ResponseInterface $response,
        private readonly \Closure $read,
    ) {
    }

    /**
     * @return array<string, mixed>|null null while the server has not finished answering
     */
    public function poll(): ?array
    {
        foreach ($this->http->stream($this->response, 0.0) as $chunk) {
            if ($chunk->isTimeout()) {
                return null;
            }
            if ($chunk->isFirst()) {
                // reading the status marks an error status as handled: ApiClient turns it into its own exceptions
                $this->response->getStatusCode();
            }
            if ($chunk->isLast()) {
                return ($this->read)($this->response);
            }
        }

        return null;
    }

    public function cancel(): void
    {
        $this->response->cancel();
    }
}
