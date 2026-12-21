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

namespace App\Tests\EventListener;

use App\EventListener\ApiCsrfListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiCsrfListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, string>, 3: bool}>
     */
    public static function cases(): iterable
    {
        yield 'no origin information' => ['POST', '/api/web/conversations', [], true];
        yield 'foreign origin' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://evil.example'], true];
        yield 'same origin header' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://ada.test'], false];
        yield 'same origin referer only' => ['POST', '/api/web/conversations', ['HTTP_REFERER' => 'https://ada.test/chat/'], false];
        yield 'fetch metadata same-origin' => ['POST', '/api/web/conversations', ['HTTP_SEC_FETCH_SITE' => 'same-origin'], false];
        yield 'fetch metadata cross-site wins over origin' => ['POST', '/api/web/conversations', ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://ada.test'], true];
        yield 'same-site is not same-origin' => ['POST', '/api/web/conversations', ['HTTP_SEC_FETCH_SITE' => 'same-site'], true];
        yield 'navigation straight to the url (none)' => ['POST', '/api/web/conversations', ['HTTP_SEC_FETCH_SITE' => 'none', 'HTTP_ORIGIN' => 'https://ada.test'], true];
        yield 'same host, other port' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://ada.test:8443'], true];
        yield 'same host, downgraded scheme' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'http://ada.test'], true];
        yield 'explicit default port' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://ada.test:443'], false];
        yield 'host case is irrelevant' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://ADA.test'], false];
        yield 'null origin' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'null'], true];
        yield 'malformed origin' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://'], true];
        yield 'suffix lookalike host' => ['POST', '/api/web/conversations', ['HTTP_ORIGIN' => 'https://ada.test.evil.example'], true];
        yield 'safe method never blocked' => ['GET', '/api/web/me', [], false];
        yield 'percent-encoded path' => ['POST', '/api/%77eb/conversations', [], true];
        yield 'outside the web api' => ['POST', '/api/cli/conversations', [], false];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('cases')]
    public function testItBlocksOnlyUnsafeRequestsNotComingFromTheSameOrigin(string $method, string $path, array $server, bool $blocked): void
    {
        $request = Request::create('https://ada.test'.$path, $method, server: $server);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new ApiCsrfListener())->onKernelRequest($event);

        self::assertSame($blocked, $event->hasResponse());
        if ($blocked) {
            self::assertSame(403, $event->getResponse()?->getStatusCode());
            self::assertSame('application/problem+json', $event->getResponse()->headers->get('Content-Type'));
            self::assertSame('csrf', json_decode((string) $event->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['code']);
        }
    }
}
