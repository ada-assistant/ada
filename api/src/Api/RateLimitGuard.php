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

namespace App\Api;

use App\Api\Problem\ApiProblemException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final readonly class RateLimitGuard
{
    public function __construct(private ?LoggerInterface $logger = null, private ?RequestStack $requests = null)
    {
    }

    public function consume(RateLimiterFactory $limiter, string $key): void
    {
        $limit = $limiter->create($key)->consume();
        if ($limit->isAccepted()) {
            return;
        }

        // the route says which limiter; the key is left out, it may be an address or an email
        $this->logger?->info('A request was rate limited.', [
            'route' => $this->requests?->getCurrentRequest()?->attributes->get('_route'),
            'retry_after' => max(1, $limit->getRetryAfter()->getTimestamp() - time()),
        ]);

        throw new ApiProblemException(429, 'too_many_requests', headers: ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]);
    }
}
