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

use App\Channel\InboundEvent;
use App\Channel\Mattermost\MattermostGateway;
use App\Channel\Socket\JsonSocketFactory;
use App\Channel\Socket\JsonSocketInterface;
use App\Repository\ChannelThreadRepository;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class MattermostGatewayTest extends MattermostTestCase
{
    private ArrayAdapter $cache;
    private MockClock $clock;
    /** @var list<array<string, mixed>> */
    private array $sent = [];
    private bool $closed = false;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->clock = new MockClock();
    }

    public function testItAuthenticatesAsTheBotThenHandsOverADirectMessage(): void
    {
        $events = $this->listen([['event' => 'hello'], $this->posted(['id' => 'p1', 'message' => 'Hello Ada'], 'D', '@lea')]);

        self::assertSame(['seq' => 1, 'action' => 'authentication_challenge', 'data' => ['token' => self::TOKEN]], $this->sent[0]);
        self::assertCount(1, $events);
        self::assertSame(['mattermost', 'p1', 'user1', 'lea', 'chan:p1', true, 'Hello Ada'], [$events[0]->channel, $events[0]->dedupeKey, $events[0]->user->id, $events[0]->user->displayName, $events[0]->threadKey, $events[0]->direct, $events[0]->text]);
        self::assertTrue($this->closed);
    }

    public function testAReplyBelongsToTheThreadOfItsRoot(): void
    {
        $events = $this->listen([$this->posted(['id' => 'p2', 'root_id' => 'p1', 'message' => 'And then?'], 'D')]);

        self::assertSame('chan:p1', $events[0]->threadKey);
    }

    public function testItsOwnPostsSystemPostsAndOtherBotsAreNotHandedOver(): void
    {
        $events = $this->listen([
            $this->posted(['id' => 'p1', 'user_id' => self::BOT], 'D'),
            $this->posted(['id' => 'p2', 'type' => 'system_join_channel'], 'D'),
            $this->posted(['id' => 'p3', 'props' => ['from_bot' => 'true']], 'D'),
            $this->posted(['id' => 'p4', 'props' => ['from_webhook' => 'true']], 'D'),
            ['event' => 'typing', 'data' => []],
            ['event' => 'posted', 'data' => ['post' => 'not json']],
        ]);

        self::assertSame([], $events);
    }

    public function testInAChannelOnlyWhatMentionsTheBotIsHandedOverAndNeverAsDirect(): void
    {
        $events = $this->listen([
            $this->posted(['id' => 'p1', 'message' => 'Lunch?'], 'O'),
            $this->posted(['id' => 'p2', 'message' => '@ada lunch?'], 'O', mentions: [self::BOT]),
            $this->posted(['id' => 'p3', 'message' => '@bob lunch?'], 'P', mentions: ['someoneelse']),
        ]);

        self::assertCount(1, $events);
        self::assertSame(['p2', false], [$events[0]->dedupeKey, $events[0]->direct]);
    }

    public function testMentionsCanBeKeptToSomeChannelsWhileDirectMessagesAlwaysPass(): void
    {
        $events = $this->listen([
            $this->posted(['id' => 'p1', 'channel_id' => 'elsewhere', 'message' => '@ada lunch?'], 'O', mentions: [self::BOT]),
            $this->posted(['id' => 'p2', 'channel_id' => 'support', 'message' => '@ada lunch?'], 'O', mentions: [self::BOT]),
            $this->posted(['id' => 'p3', 'channel_id' => 'dm'], 'D'),
        ], options: ['allowed_channels' => ['support']]);

        self::assertSame(['p2', 'p3'], array_map(static fn (InboundEvent $e): string => $e->dedupeKey, $events));
    }

    public function testTheFilesOfAPostComeWithIt(): void
    {
        $events = $this->listen([
            $this->posted(['id' => 'p1', 'file_ids' => ['f1'], 'metadata' => ['files' => [['id' => 'f1', 'name' => 'report.pdf', 'size' => 2048]]]], 'D'),
            $this->posted(['id' => 'p2', 'file_ids' => ['f2']], 'D'),
        ]);

        self::assertSame([[['f1', 'report.pdf', 2048]], [['f2', 'attachment', null]]], array_map(static fn (InboundEvent $e): array => array_map(static fn ($a): array => [$a->ref, $a->name, $a->size], $e->attachments), $events));
    }

    public function testAfterACutWhatWasWrittenMeanwhileInKnownConversationsIsReadBack(): void
    {
        // a first connection saw a post at t=1000
        $this->listen([$this->posted(['id' => 'p1', 'create_at' => 1000], 'D')]);
        $this->requests = [];

        $events = $this->listen([], knownThreads: ['chan:p1'], since: [
            ['id' => 'p1', 'create_at' => 1000, 'message' => 'edited meanwhile'],
            ['id' => 'p2', 'create_at' => 2000, 'message' => 'Missed while down'],
            ['id' => 'p3', 'create_at' => 2500, 'user_id' => self::BOT, 'message' => 'Ada herself'],
        ]);

        self::assertContains('GET /channels/chan/posts?since=1000', $this->calls());
        self::assertSame(['p2'], array_map(static fn (InboundEvent $e): string => $e->dedupeKey, $events));
        self::assertTrue($events[0]->direct);
    }

    public function testAFirstStartReadsNothingBack(): void
    {
        $this->listen([], knownThreads: ['chan:p1']);

        self::assertSame(['GET /users/me'], $this->calls());
    }

    public function testASilentConnectionIsGivenUpSoTheSupervisorOpensAFreshOne(): void
    {
        $polls = 0;
        $events = $this->listen([], onIdle: function () use (&$polls): void {
            ++$polls;
            $this->clock->sleep(40);
        }, stopAfterFrames: false);

        self::assertSame([], $events);
        self::assertSame(3, $polls, 'given up once the silence passed 90 s');
        self::assertTrue($this->closed);
    }

    public function testALostConnectionEndsTheListenerWithoutLosingWhatWasHeard(): void
    {
        $events = $this->listen([$this->posted(['id' => 'p1'], 'D'), new \RuntimeException('lost, with a token in the message')]);

        self::assertCount(1, $events);
        self::assertTrue($this->closed);
    }

    /**
     * @param array<string, mixed> $post
     * @param list<string>         $mentions
     *
     * @return array<string, mixed>
     */
    private function posted(array $post, string $channelType, string $sender = '@someone', array $mentions = []): array
    {
        $post += ['id' => 'p', 'user_id' => 'user1', 'channel_id' => 'chan', 'root_id' => '', 'message' => 'Hello', 'type' => '', 'create_at' => 1000];

        return ['event' => 'posted', 'data' => ['post' => json_encode($post), 'channel_type' => $channelType, 'sender_name' => $sender, 'mentions' => json_encode($mentions)]];
    }

    /**
     * @param list<array<string, mixed>|\RuntimeException> $frames
     * @param list<string>                                 $knownThreads
     * @param list<array<string, mixed>>                   $since        what the server returns for a channel's posts
     * @param array<string, mixed>                         $options
     *
     * @return list<InboundEvent>
     */
    private function listen(array $frames, array $knownThreads = [], array $since = [], ?\Closure $onIdle = null, bool $stopAfterFrames = true, array $options = []): array
    {
        $this->sent = [];
        $this->closed = false;
        $socket = new class($frames, $this->sent, $this->closed, $onIdle) implements JsonSocketInterface {
            /**
             * @param list<array<string, mixed>|\RuntimeException> $frames
             * @param list<array<string, mixed>>                   $sent
             */
            public function __construct(public array $frames, private array &$sent, private bool &$closed, private ?\Closure $onIdle)
            {
            }

            public function send(array $frame): void
            {
                $this->sent[] = $frame;
            }

            public function receive(float $timeoutSeconds): ?array
            {
                $next = array_shift($this->frames);
                if ($next instanceof \RuntimeException) {
                    throw $next;
                }
                if (null === $next && null !== $this->onIdle) {
                    ($this->onIdle)();
                }

                return $next;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $sockets = $this->createStub(JsonSocketFactory::class);
        $sockets->method('open')->willReturn($socket);
        $threads = $this->createStub(ChannelThreadRepository::class);
        $threads->method('findRecentDirectKeys')->willReturn($knownThreads);
        $defaults = ['user_id' => 'user1', 'channel_id' => 'chan', 'root_id' => '', 'message' => '', 'type' => ''];
        $client = $this->client(static fn (string $method, string $path): ?array => str_contains($path, '/posts?since=')
            ? ['posts' => array_column(array_map(static fn (array $p): array => $p + $defaults, $since), null, 'id')]
            : null, $options);

        $events = [];
        new MattermostGateway($client, $sockets, $threads, $this->cache, $this->clock, new NullLogger())->listen(
            static function (InboundEvent $event) use (&$events): void {
                $events[] = $event;
            },
            static fn (): bool => $stopAfterFrames && [] === $socket->frames,
        );

        return $events;
    }
}
