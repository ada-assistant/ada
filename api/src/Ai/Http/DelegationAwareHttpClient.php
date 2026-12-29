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

namespace App\Ai\Http;

use App\Ai\Subagent\DelegationSlot;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Lets the sub-tasks running side by side wait for their model together. A sub-task's completion
 * is not streamed: its caller blocks on the answer, and the other sub-tasks with it. Here the wait
 * happens before the response is handed back, a slice at a time, giving the hand to the other
 * delegations in between (App\Ai\Toolbox\DelegationInterleavingExecutor); the requests in flight on
 * the same client move forward whichever of them is being watched.
 *
 * Nothing changes outside of overlapping delegations, nor for a streamed request.
 */
final readonly class DelegationAwareHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private DelegationSlot $slot,
        // how long a response may stay silent: the client's own idle timeout is not consulted by a zero-second look
        private float $idleTimeout = 120.0,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = $this->client->request($method, $url, $options);
        if (null === $this->slot->current() || false === ($options['buffer'] ?? true) || true === ($options['json']['stream'] ?? false)) {
            return $response;
        }

        $silentSince = microtime(true);
        try {
            while (true) {
                foreach ($this->client->stream($response, 0.0) as $chunk) {
                    if ($chunk->isTimeout()) {
                        break;
                    }

                    if ($chunk->isLast()) {
                        return $response;
                    }

                    $silentSince = microtime(true);
                }

                if (microtime(true) - $silentSince >= $this->idleTimeout) {
                    $response->cancel();

                    return $response;
                }

                \Fiber::suspend();
            }
        } catch (\Throwable) {
            // whatever went wrong is told again, by the response, to the code that reads it
            return $response;
        }
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->client->withOptions($options), $this->slot, $this->idleTimeout);
    }
}
