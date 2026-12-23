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

use App\Http\RequestOrigin;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestOriginTest extends TestCase
{
    public function testItReadsTheBrowserTheSystemAndATruncatedAddress(): void
    {
        $origin = RequestOrigin::of(new Request(server: [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/140.0 Safari/537.36',
            'REMOTE_ADDR' => '203.0.113.42',
        ]));

        self::assertSame('Chrome', $origin->browser);
        self::assertSame('macOS', $origin->os);
        self::assertSame('203.0.113.0', $origin->ip);
    }

    public function testAnIpv6AddressKeepsItsPrefix(): void
    {
        self::assertSame('2001:db8:1234::', RequestOrigin::anonymizedIp(new Request(server: ['REMOTE_ADDR' => '2001:db8:1234:5678:9abc:def0:1234:5678'])));
    }

    public function testNothingIsInvented(): void
    {
        $origin = RequestOrigin::of(new Request());

        self::assertNull($origin->browser);
        self::assertNull($origin->os);
        self::assertNull($origin->ip);
    }
}
