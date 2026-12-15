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

use App\Channel\InboundEvent;
use App\Channel\InboundKind;
use App\Channel\Slack\SlackGateway;
use App\Channel\Socket\JsonSocketFactory;
use App\Channel\Socket\JsonSocketInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class SlackGatewayTest extends SlackTestCase
{
    /** @var list<string> "queued" and "ack <envelope>" in the order they happened */
    private array $order = [];
    private bool $closed = false;

    public function testADirectMessageIsHandedOverThenItsEnvelopeAcknowledged(): void
    {
        $events = $this->listen([['type' => 'hello'], $this->envelope('e1', $this->message(['text' => 'Hello &amp; welcome']))]);

        self::assertSame(['auth.test', 'apps.connections.open'], $this->methods());
        self::assertCount(1, $events);
        self::assertSame(['slack', 'Ev1', 'U0LEA', 'D0LEA:1700000000.000100', true, 'Hello & welcome', '1700000000.000100'], [$events[0]->channel, $events[0]->dedupeKey, $events[0]->user->id, $events[0]->threadKey, $events[0]->direct, $events[0]->text, $events[0]->messageRef]);
        self::assertSame(['queued', 'ack e1'], $this->order, 'acknowledged once queued: Slack sends an unanswered envelope again');
        self::assertTrue($this->closed);
    }

    public function testAReplyBelongsToTheThreadOfItsRoot(): void
    {
        $events = $this->listen([$this->envelope('e1', $this->message(['ts' => '1700000000.000200', 'thread_ts' => '1700000000.000100']))]);

        self::assertSame('D0LEA:1700000000.000100', $events[0]->threadKey);
    }

    public function testWhatIsNotAPersonWritingIsAcknowledgedAndNotHandedOver(): void
    {
        $events = $this->listen([
            $this->envelope('e1', $this->message(['bot_id' => 'B0ADA'])),
            $this->envelope('e2', $this->message(['user' => self::BOT])),
            $this->envelope('e3', $this->message(['subtype' => 'message_changed', 'hidden' => true])),
            $this->envelope('e4', $this->message(['subtype' => 'channel_join'])),
            $this->envelope('e5', $this->message([]), team: 'T0OTHER'),
            $this->envelope('e6', ['type' => 'reaction_added', 'user' => 'U0LEA']),
            ['type' => 'events_api', 'payload' => []],
        ]);

        self::assertSame([], $events);
        self::assertSame(['ack e1', 'ack e2', 'ack e3', 'ack e4', 'ack e5', 'ack e6'], $this->order);
    }

    public function testAFileSharedWithATextIsStillAMessage(): void
    {
        $events = $this->listen([$this->envelope('e1', $this->message(['subtype' => 'file_share', 'text' => 'Look at this']))]);

        self::assertSame('Look at this', $events[0]->text);
    }

    public function testSharedFilesComeWithTheirMessageAtTheAddressSlackGives(): void
    {
        $events = $this->listen([$this->envelope('e1', $this->message(['subtype' => 'file_share', 'files' => [
            ['id' => 'F1', 'name' => 'notes.txt', 'size' => 12, 'url_private' => 'https://files.slack.com/files-pri/T1-F1/notes.txt', 'url_private_download' => 'https://files.slack.com/files-pri/T1-F1/download/notes.txt'],
            ['id' => 'F2', 'name' => 'external', 'mode' => 'external'],
        ]]))]);

        self::assertSame([['https://files.slack.com/files-pri/T1-F1/download/notes.txt', 'notes.txt', 12]], array_map(static fn ($a): array => [$a->ref, $a->name, $a->size], $events[0]->attachments));
    }

    public function testInAChannelOnlyWhatMentionsTheBotIsHandedOverWithoutTheMention(): void
    {
        $events = $this->listen([
            $this->envelope('e1', $this->message(['channel' => 'C0GEN', 'channel_type' => 'channel', 'text' => 'Lunch?'])),
            $this->envelope('e2', $this->message(['channel' => 'C0GEN', 'channel_type' => 'channel', 'text' => '<@'.self::BOT.'> lunch?'])),
        ]);

        self::assertCount(1, $events);
        self::assertSame([false, 'lunch?', 'C0GEN:1700000000.000100'], [$events[0]->direct, $events[0]->text, $events[0]->threadKey]);
    }

    public function testMentionsCanBeKeptToSomeChannelsWhileDirectMessagesAlwaysPass(): void
    {
        $events = $this->listen([
            $this->envelope('e1', $this->message(['channel' => 'C0GEN', 'channel_type' => 'channel', 'text' => '<@'.self::BOT.'> lunch?'])),
            $this->envelope('e2', $this->message(['channel' => 'C0SUP', 'channel_type' => 'channel', 'text' => '<@'.self::BOT.'> lunch?'])),
            $this->envelope('e3', $this->message([])),
        ], ['allowed_channels' => ['C0SUP']]);

        self::assertSame(['C0SUP:1700000000.000100', 'D0LEA:1700000000.000100'], array_map(static fn (InboundEvent $e): string => $e->threadKey, $events));
    }

    public function testAClickIsHandedOverWithWhoClickedAndWhatTheButtonCarried(): void
    {
        $events = $this->listen([['envelope_id' => 'e1', 'type' => 'interactive', 'payload' => [
            'type' => 'block_actions',
            'team' => ['id' => self::TEAM],
            'user' => ['id' => 'U0LEA', 'username' => 'lea'],
            'channel' => ['id' => 'D0LEA'],
            'message' => ['ts' => '1700000000.000300', 'thread_ts' => '1700000000.000100'],
            'actions' => [['action_id' => 'allow', 'value' => 'a:4:y:0123456789abcdef']],
        ]]]);

        self::assertSame([InboundKind::ACTION, 'U0LEA', 'a:4:y:0123456789abcdef', '1700000000.000300', 'D0LEA:1700000000.000100', true], [$events[0]->kind, $events[0]->user->id, $events[0]->actionData, $events[0]->messageRef, $events[0]->threadKey, $events[0]->direct]);
        self::assertSame(['queued', 'ack e1'], $this->order);
    }

    public function testAClickFromAnotherWorkspaceIsNotHandedOver(): void
    {
        $events = $this->listen([['envelope_id' => 'e1', 'type' => 'interactive', 'payload' => ['type' => 'block_actions', 'team' => ['id' => 'T0OTHER'], 'user' => ['id' => 'U1'], 'channel' => ['id' => 'D1'], 'message' => ['ts' => '1.1'], 'actions' => [['value' => 'x']]]]]);

        self::assertSame([], $events);
    }

    public function testSlackAnnouncingADisconnectEndsTheListenerForAFreshConnection(): void
    {
        $events = $this->listen([['type' => 'disconnect', 'reason' => 'refresh_requested'], $this->envelope('e1', $this->message([]))]);

        self::assertSame([], $events, 'what follows comes on the next connection');
        self::assertTrue($this->closed);
    }

    public function testTheWorkspaceCanBePinnedInTheConfiguration(): void
    {
        $events = $this->listen([$this->envelope('e1', $this->message([]), team: 'T0PINNED')], options: ['team_id' => 'T0PINNED']);

        self::assertCount(1, $events);
    }

    /**
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function message(array $over): array
    {
        return $over + ['type' => 'message', 'channel_type' => 'im', 'channel' => 'D0LEA', 'user' => 'U0LEA', 'text' => 'Hello', 'ts' => '1700000000.000100'];
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function envelope(string $id, array $event, string $team = self::TEAM): array
    {
        return ['envelope_id' => $id, 'type' => 'events_api', 'payload' => ['team_id' => $team, 'event_id' => 'Ev'.substr($id, 1), 'event' => $event]];
    }

    /**
     * @param list<array<string, mixed>> $frames
     * @param array<string, mixed>       $options
     *
     * @return list<InboundEvent>
     */
    private function listen(array $frames, array $options = []): array
    {
        $this->order = [];
        $this->closed = false;
        $socket = new class($frames, $this->order, $this->closed) implements JsonSocketInterface {
            /**
             * @param list<array<string, mixed>> $frames
             * @param list<string>               $order
             */
            public function __construct(public array $frames, private array &$order, private bool &$closed)
            {
            }

            public function send(array $frame): void
            {
                $this->order[] = 'ack '.$frame['envelope_id'];
            }

            public function receive(float $timeoutSeconds): ?array
            {
                return array_shift($this->frames);
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };
        $sockets = $this->createStub(JsonSocketFactory::class);
        $sockets->method('open')->willReturn($socket);

        $events = [];
        new SlackGateway($this->client(options: $options), $sockets, new MockClock(), new NullLogger())->listen(
            function (InboundEvent $event) use (&$events): void {
                $events[] = $event;
                $this->order[] = 'queued';
            },
            static fn (): bool => [] === $socket->frames,
        );

        return $events;
    }
}
