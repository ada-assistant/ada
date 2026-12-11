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

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class AiHttpRetryStrategy implements RetryStrategyInterface
{
    /**
     * @param list<int>      $delaysMs          waits between the retries of a transport error or a 5xx
     * @param list<int>|null $rateLimitDelaysMs waits between the retries of a 429 — a provider's limit
     *                                          is per minute, so the few seconds a 5xx deserves would
     *                                          only burn the retries; null shares $delaysMs. The client
     *                                          must allow as many retries as the longer of the two lists
     */
    public function __construct(
        private readonly array $delaysMs = [1_000, 5_000],
        private readonly ?array $rateLimitDelaysMs = null,
    ) {
    }

    public function shouldRetry(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): bool
    {
        $retried = $context->getInfo('retry_count') ?? 0;

        // a transport error only reaches the strategy before the 1st chunk (RetryableHttpClient
        // calls passthru() once streaming starts), so replaying it here is safe — no token
        // has been emitted yet, unlike a mid-stream idle timeout (handled by AssistantStreamer).
        if (null !== $exception) {
            return $retried < \count($this->delaysMs);
        }

        $status = $context->getStatusCode();

        if (429 === $status) {
            return $retried < \count($this->rateLimitDelays());
        }

        return \in_array($status, [500, 502, 503, 504], true) && $retried < \count($this->delaysMs);
    }

    // a provider's Retry-After header, if sent, is honoured by RetryableHttpClient before this runs
    public function getDelay(AsyncContext $context, ?string $responseContent, ?TransportExceptionInterface $exception): int
    {
        $index = $context->getInfo('retry_count') ?? 0;
        $delays = null === $exception && 429 === $context->getStatusCode() ? $this->rateLimitDelays() : $this->delaysMs;
        $lastKey = array_key_last($delays) ?? 0;

        return $delays[$index] ?? $delays[$lastKey] ?? 5_000;
    }

    /**
     * @return list<int>
     */
    private function rateLimitDelays(): array
    {
        return $this->rateLimitDelaysMs ?? $this->delaysMs;
    }
}
