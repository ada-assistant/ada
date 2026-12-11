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

use App\EventListener\ApiErrorFormatListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiErrorFormatListenerTest extends TestCase
{
    public function testAnApiPathIsAnsweredInJson(): void
    {
        self::assertSame('json', $this->handle('/api/web/unknown')->getRequestFormat());
    }

    public function testAnotherPathKeepsItsFormat(): void
    {
        self::assertSame('html', $this->handle('/devices/verify')->getRequestFormat());
    }

    public function testAFormatSetByARouteIsLeftAlone(): void
    {
        $request = Request::create('/api/web/x');
        $request->attributes->set('_format', 'xml');

        $this->dispatch($request);

        self::assertSame('xml', $request->getRequestFormat());
    }

    private function handle(string $path): Request
    {
        $request = Request::create($path);
        $this->dispatch($request);

        return $request;
    }

    private function dispatch(Request $request): void
    {
        (new ApiErrorFormatListener())->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
