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

namespace App\Tests\Channel\Mattermost;

use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelGatewayInterface;
use App\Channel\ChannelRegistry;
use App\Channel\ChannelWebhookInterface;
use App\Channel\Mattermost\MattermostAdapter;
use App\Channel\Mattermost\MattermostClient;
use App\Channel\Mattermost\MattermostGateway;
use App\Channel\Mattermost\MattermostWebhook;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MattermostKernelSmokeTest extends KernelTestCase
{
    public function testThePlatformIsWiredWithItsThreeContracts(): void
    {
        self::assertInstanceOf(ChannelAdapterInterface::class, self::getContainer()->get(MattermostAdapter::class));
        self::assertInstanceOf(ChannelGatewayInterface::class, self::getContainer()->get(MattermostGateway::class));
        self::assertInstanceOf(ChannelWebhookInterface::class, self::getContainer()->get(MattermostWebhook::class));
        self::assertSame(MattermostClient::NAME, self::getContainer()->get(MattermostAdapter::class)->name());
    }

    // config.test.json sets up the fake app only: Mattermost exists in the container and answers nothing
    public function testItStaysOffUntilTheOperatorSetsItUp(): void
    {
        $registry = self::getContainer()->get(ChannelRegistry::class);

        self::assertFalse($registry->isActive(MattermostClient::NAME));
        self::assertNull($registry->adapter(MattermostClient::NAME));
        self::assertNotContains(MattermostClient::NAME, $registry->gatewayNames());
    }
}
