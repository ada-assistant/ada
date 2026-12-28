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

namespace App\Tests\Messenger;

use App\Entity\Conversation;
use App\Enum\ConversationSurface;
use App\Health\HeartbeatRepository;
use App\Health\HeartbeatRow;
use App\Messenger\ChatTurnRouter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChatTurnRouterTest extends TestCase
{
    private const string NOW = '2026-12-28T12:00:00+00:00';

    public function testATerminalTurnHasItsOwnQueueWhileItsWorkerIsAlive(): void
    {
        $router = $this->router([$this->row('worker:host-a:chat', 5), $this->row('worker:host-b:chat_cli', 5)]);

        self::assertSame('chat_cli', $router->transportFor($this->conversation(ConversationSurface::CLI)));
        self::assertSame('chat', $router->transportFor($this->conversation(ConversationSurface::WEB)));
        self::assertSame('chat', $router->transportFor(null));
    }

    public function testWithoutThatWorkerATerminalTurnWaitsWithTheOthers(): void
    {
        $terminal = $this->conversation(ConversationSurface::CLI);

        self::assertSame('chat', $this->router([$this->row('worker:host-a:chat', 5)])->transportFor($terminal));
        // stopped long ago, and not in the middle of a turn
        self::assertSame('chat', $this->router([$this->row('worker:host-b:chat_cli', 600)])->transportFor($terminal));
        // a gateway named like the queue is no worker
        self::assertSame('chat', $this->router([$this->row('gateway:host-b:chat_cli', 5)])->transportFor($terminal));
    }

    public function testAWorkerBusyInALongTurnIsStillThere(): void
    {
        $router = $this->router([$this->row('worker:host-b:background,chat_cli', 600, busyFor: 600)]);

        self::assertSame('chat_cli', $router->transportFor($this->conversation(ConversationSurface::CLI)));
    }

    public function testAHeartbeatTableThatCannotBeReadFallsBackToTheCommonQueue(): void
    {
        $heartbeats = $this->createStub(HeartbeatRepository::class);
        $heartbeats->method('all')->willThrowException(new \RuntimeException('no such table'));

        self::assertSame('chat', (new ChatTurnRouter($heartbeats, new MockClock(self::NOW)))->transportFor($this->conversation(ConversationSurface::CLI)));
    }

    /**
     * @param list<HeartbeatRow> $rows
     */
    private function router(array $rows): ChatTurnRouter
    {
        $heartbeats = $this->createStub(HeartbeatRepository::class);
        $heartbeats->method('all')->willReturn($rows);

        return new ChatTurnRouter($heartbeats, new MockClock(self::NOW));
    }

    private function row(string $name, int $beatSecondsAgo, ?int $busyFor = null): HeartbeatRow
    {
        $now = new \DateTimeImmutable(self::NOW);

        return new HeartbeatRow($name, $now->modify(\sprintf('-%d seconds', $beatSecondsAgo)), null === $busyFor ? null : $now->modify(\sprintf('-%d seconds', $busyFor)), null);
    }

    private function conversation(ConversationSurface $surface): Conversation
    {
        return (new Conversation())->setSurface($surface);
    }
}
