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

namespace App\Tests\Api;

use App\Api\Problem\ApiProblemException;
use App\Api\RateLimitGuard;
use App\Tests\Double\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RateLimitGuardTest extends TestCase
{
    public function testTheCallsWithinTheLimitPassAndTheNextOneIsRefused(): void
    {
        $guard = new RateLimitGuard();
        $limiter = new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());

        $guard->consume($limiter, 'user-1');
        $guard->consume($limiter, 'user-2');

        try {
            $guard->consume($limiter, 'user-1');
            self::fail('The second call for the same key must be refused.');
        } catch (ApiProblemException $e) {
            self::assertSame(429, $e->getStatusCode());
            self::assertSame('too_many_requests', $e->problemCode);
            self::assertGreaterThanOrEqual(1, (int) $e->getHeaders()['Retry-After']);
        }
    }

    public function testARefusalIsLoggedWithTheRouteButNeverTheKey(): void
    {
        $logger = new RecordingLogger();
        $requests = new RequestStack();
        $requests->push(Request::create('/api/web/login', 'POST', server: [], parameters: []));
        $requests->getCurrentRequest()?->attributes->set('_route', 'api_web_login');
        $guard = new RateLimitGuard($logger, $requests);
        $limiter = new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], new InMemoryStorage());

        $guard->consume($limiter, 'someone@example.com');
        try {
            $guard->consume($limiter, 'someone@example.com');
        } catch (ApiProblemException) {
        }

        self::assertSame('api_web_login', $logger->records[0]['context']['route']);
        self::assertStringNotContainsString('someone@example.com', $logger->dump());
    }
}
