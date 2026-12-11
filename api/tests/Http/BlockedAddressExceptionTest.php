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

use App\Http\BlockedAddressException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

final class BlockedAddressExceptionTest extends TestCase
{
    public function testItRecognisesWhatTheRealPublicNetworkClientThrows(): void
    {
        $client = new NoPrivateNetworkHttpClient(new MockHttpClient());

        try {
            $client->request('GET', 'http://127.0.0.1/admin');
            self::fail('A loopback address must be refused.');
        } catch (TransportException $e) {
            self::assertInstanceOf(BlockedAddressException::class, BlockedAddressException::from($e), 'Symfony changed the wording of its refusal: update BlockedAddressException::from()');
        }
    }

    public function testAnotherTransportFailureIsNotABlock(): void
    {
        self::assertNull(BlockedAddressException::from(new TransportException('Operation timed out after 10001 milliseconds.')));
        self::assertNull(BlockedAddressException::from(new \RuntimeException('Host "x" is blocked for "y".')));
    }
}
