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

namespace App\Tests\Security;

use App\Security\WebAccessDeniedHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class WebAccessDeniedHandlerTest extends TestCase
{
    public function testAnApiRequestGetsAJson403(): void
    {
        $response = (new WebAccessDeniedHandler())->handle(Request::create('/api/web/me'), new AccessDeniedException());

        self::assertSame(403, $response?->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['status' => 403, 'code' => 'forbidden'], self::problem($response));
    }

    /**
     * @return array{status: mixed, code: mixed}
     */
    private static function problem(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return ['status' => $body['status'], 'code' => $body['code']];
    }

    public function testABrowserNavigationKeepsTheDefaultHandling(): void
    {
        self::assertNull((new WebAccessDeniedHandler())->handle(Request::create('/devices/verify'), new AccessDeniedException()));
    }
}
