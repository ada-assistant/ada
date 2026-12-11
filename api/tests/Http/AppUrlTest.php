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

namespace App\Tests\Http;

use App\Http\AppUrl;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

final class AppUrlTest extends TestCase
{
    public function testItBuildsAnAbsoluteUrlFromTheRouterContext(): void
    {
        self::assertSame('https://ada.test/chat/abc#message-4', $this->appUrl(new RequestContext(host: 'ada.test', scheme: 'https'))->absolute('/chat/abc#message-4'));
    }

    public function testItKeepsANonDefaultPort(): void
    {
        self::assertSame('http://localhost:8080/login', $this->appUrl(new RequestContext(host: 'localhost', scheme: 'http', httpPort: 8080))->absolute('login'));
    }

    private function appUrl(RequestContext $context): AppUrl
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($context);

        return new AppUrl($router);
    }
}
