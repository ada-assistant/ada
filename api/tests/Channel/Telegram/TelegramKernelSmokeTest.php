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

namespace App\Tests\Channel\Telegram;

use App\Channel\ChannelRegistry;
use App\Channel\Telegram\TelegramAdapter;
use App\Channel\Telegram\TelegramClient;
use App\Channel\Telegram\TelegramGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class TelegramKernelSmokeTest extends KernelTestCase
{
    public function testThePlatformIsWiredAndOffUntilSetUp(): void
    {
        self::assertSame(TelegramClient::NAME, self::getContainer()->get(TelegramAdapter::class)->name());
        self::assertSame(TelegramClient::NAME, self::getContainer()->get(TelegramGateway::class)->name());
        self::assertFalse(self::getContainer()->get(ChannelRegistry::class)->isActive(TelegramClient::NAME));
    }

    // the framework's clients log each request with its URL, and Telegram's URLs hold the bot token
    public function testItsCallsGoThroughAClientThatLogsAndTracesNothing(): void
    {
        $client = self::getContainer()->get('app.http_client.unlogged');

        self::assertInstanceOf(HttpClientInterface::class, $client);
        self::assertNotInstanceOf(TraceableHttpClient::class, $client);
        self::assertNotSame(self::getContainer()->get('http_client'), $client);

        // no logger was handed to it by the container either
        for ($class = new \ReflectionObject($client); false !== $class; $class = $class->getParentClass()) {
            if ($class->hasProperty('logger')) {
                self::assertNull($class->getProperty('logger')->getValue($client));
            }
        }
    }
}
