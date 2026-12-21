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

namespace App\Tests\Command;

use App\Channel\ExternalUser;
use App\Channel\InboundEvent;
use App\Health\HeartbeatRepository;
use App\Message\ChannelInbound;
use App\Tests\Double\FakeChannel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ChannelsListenCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        FakeChannel::reset();
    }

    public function testWhatTheGatewayHearsIsQueuedBeforeItIsAcknowledged(): void
    {
        FakeChannel::$pending = [
            InboundEvent::message(FakeChannel::NAME, 'e1', new ExternalUser('u1'), 'dm-1', true, 'Hello'),
            InboundEvent::message(FakeChannel::NAME, 'e2', new ExternalUser('u1'), 'dm-1', true, 'Again'),
        ];

        $tester = $this->tester();
        $tester->execute(['channel' => FakeChannel::NAME]);

        $tester->assertCommandIsSuccessful();
        $queued = array_map(static fn ($envelope) => $envelope->getMessage(), self::getContainer()->get('messenger.transport.channels')->getSent());
        self::assertCount(2, $queued);
        self::assertContainsOnlyInstancesOf(ChannelInbound::class, $queued);
        self::assertSame(['e1', 'e2'], array_map(static fn (ChannelInbound $m): string => $m->event->dedupeKey, $queued));
        self::assertSame(['e1', 'e2'], FakeChannel::$acknowledged);
    }

    public function testTheGatewayLeavesNoHeartbeatBehindWhenItEnds(): void
    {
        $tester = $this->tester();
        $tester->execute(['channel' => FakeChannel::NAME]);

        self::assertSame([], array_filter(
            self::getContainer()->get(HeartbeatRepository::class)->all(),
            static fn ($row): bool => str_starts_with($row->name, 'gateway:'),
        ));
    }

    public function testAPlatformThatIsNotSetUpIsRefused(): void
    {
        $tester = $this->tester();

        self::assertSame(1, $tester->execute(['channel' => 'mattermost']));
        self::assertStringContainsString('is not set up under "channels"', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('ada:channels:listen'));
    }
}
