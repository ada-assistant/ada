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

namespace App\Tests\Channel\Slack;

use App\Channel\ChannelRegistry;
use App\Channel\Slack\SlackAdapter;
use App\Channel\Slack\SlackClient;
use App\Channel\Slack\SlackGateway;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SlackKernelSmokeTest extends KernelTestCase
{
    public function testThePlatformIsWiredAndOffUntilSetUp(): void
    {
        self::assertSame(SlackClient::NAME, self::getContainer()->get(SlackAdapter::class)->name());
        self::assertSame(SlackClient::NAME, self::getContainer()->get(SlackGateway::class)->name());

        $registry = self::getContainer()->get(ChannelRegistry::class);
        self::assertFalse($registry->isActive(SlackClient::NAME));
        // messages and clicks both come through the socket: Slack has no webhook here
        self::assertNull($registry->webhook(SlackClient::NAME));
    }
}
