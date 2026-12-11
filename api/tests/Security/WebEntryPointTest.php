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

use App\Security\WebEntryPoint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class WebEntryPointTest extends TestCase
{
    public function testAnApiRequestGetsAJson401(): void
    {
        $response = $this->entryPoint()->start(Request::create('/api/web/me'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['status' => 401, 'code' => 'unauthenticated'], self::problem($response));
    }

    public function testABrowserNavigationIsSentToTheSpaLoginAndComesBack(): void
    {
        $response = $this->entryPoint()->start(Request::create('/devices/verify'));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/login?redirect=%2Fdevices%2Fverify', $response->getTargetUrl());
    }

    /**
     * @return array{status: mixed, code: mixed}
     */
    private static function problem(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return ['status' => $body['status'], 'code' => $body['code']];
    }

    private function entryPoint(): WebEntryPoint
    {
        return new WebEntryPoint();
    }
}
