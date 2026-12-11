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

use App\EventListener\CliMinVersionListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class CliMinVersionListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?string, 1: string, 2: ?string, 3: bool}>
     */
    public static function cases(): iterable
    {
        yield 'older client' => ['1.2.0', '/api/cli/me', 'ada-cli/1.1.9 (Darwin)', true];
        yield 'older client, prerelease of the minimum' => ['1.2.0', '/api/cli/me', 'ada-cli/1.2.0-rc1 (Linux)', true];
        yield 'older client on the session route' => ['1.2.0', '/api/cli/session', 'ada-cli/0.9.0', true];
        yield 'exactly the minimum' => ['1.2.0', '/api/cli/me', 'ada-cli/1.2.0 (Darwin)', false];
        yield 'newer client' => ['1.2.0', '/api/cli/me', 'ada-cli/2.0.0 (Darwin)', false];
        yield 'development build' => ['1.2.0', '/api/cli/me', 'ada-cli/0.0.0-dev (Darwin)', false];
        yield 'no user agent' => ['1.2.0', '/api/cli/me', null, false];
        yield 'another client' => ['1.2.0', '/api/cli/me', 'curl/8.0', false];
        yield 'unreadable version' => ['1.2.0', '/api/cli/me', 'ada-cli/ (Darwin)', false];
        yield 'device authorization flow is exempt' => ['1.2.0', '/api/cli/device/code', 'ada-cli/0.1.0', false];
        yield 'device token poll is exempt' => ['1.2.0', '/api/cli/device/token', 'ada-cli/0.1.0', false];
        yield 'outside the cli api' => ['1.2.0', '/api/web/me', 'ada-cli/0.1.0', false];
        yield 'lookalike prefix' => ['1.2.0', '/api/client/me', 'ada-cli/0.1.0', false];
        yield 'no minimum' => [null, '/api/cli/me', 'ada-cli/0.1.0', false];
        yield 'empty minimum' => ['', '/api/cli/me', 'ada-cli/0.1.0', false];
    }

    #[DataProvider('cases')]
    public function testItRefusesOnlyAnOutdatedCliOnTheDeviceApi(?string $min, string $path, ?string $userAgent, bool $refused): void
    {
        $request = Request::create('https://ada.test'.$path, 'GET', server: null === $userAgent ? [] : ['HTTP_USER_AGENT' => $userAgent]);
        $request->headers->remove('User-Agent');
        if (null !== $userAgent) {
            $request->headers->set('User-Agent', $userAgent);
        }
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new CliMinVersionListener($min))->onKernelRequest($event);

        self::assertSame($refused, $event->hasResponse());
        if ($refused) {
            $response = $event->getResponse();
            self::assertSame(426, $response?->getStatusCode());
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            self::assertSame($min, $response->headers->get('X-Ada-Cli-Min-Version'));
            $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame('upgrade_required', $body['code']);
            self::assertSame(\sprintf('This server requires ada-cli %s or newer.', $min), $body['detail']);
        }
    }

    public function testASubRequestIsNeverRefused(): void
    {
        $request = Request::create('https://ada.test/api/cli/me', server: ['HTTP_USER_AGENT' => 'ada-cli/0.1.0']);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST);

        (new CliMinVersionListener('1.2.0'))->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    /**
     * @return iterable<string, array{0: ?string, 1: string, 2: ?string}>
     */
    public static function responses(): iterable
    {
        yield 'cli route' => ['1.2.0', '/api/cli/me', '1.2.0'];
        yield 'device flow too' => ['1.2.0', '/api/cli/device/code', '1.2.0'];
        yield 'web route' => ['1.2.0', '/api/web/me', null];
        yield 'no minimum' => [null, '/api/cli/me', null];
    }

    #[DataProvider('responses')]
    public function testItAdvertisesTheMinimumOnCliResponses(?string $min, string $path, ?string $header): void
    {
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('https://ada.test'.$path), HttpKernelInterface::MAIN_REQUEST, new JsonResponse([]));

        (new CliMinVersionListener($min))->onKernelResponse($event);

        self::assertSame($header, $event->getResponse()->headers->get('X-Ada-Cli-Min-Version'));
    }
}
