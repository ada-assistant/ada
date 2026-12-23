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

use App\Http\RequestPath;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestPathTest extends TestCase
{
    public function testAnEscapedPathReadsLikeThePlainOne(): void
    {
        self::assertSame('/api/web/admin/users', RequestPath::of(Request::create('/api/%77eb/%61dmin%2Fusers?q=%61')));
    }

    public function testAPrefixCoversItselfAndWhatIsBelowIt(): void
    {
        self::assertTrue(RequestPath::isUnder(Request::create('/api/web/admin'), '/api/web/admin'));
        self::assertTrue(RequestPath::isUnder(Request::create('/api/web/%61dmin/users/3'), '/api/web/admin'));
        self::assertFalse(RequestPath::isUnder(Request::create('/api/web/administrative'), '/api/web/admin'));
        self::assertFalse(RequestPath::isUnder(Request::create('/api/cli/admin'), '/api/web/admin'));
    }
}
