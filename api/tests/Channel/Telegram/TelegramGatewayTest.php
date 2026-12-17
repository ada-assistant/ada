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

use App\Channel\InboundEvent;
use App\Channel\InboundKind;
use App\Channel\Telegram\TelegramGateway;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class TelegramGatewayTest extends TelegramTestCase
{
    public function testAPrivateMessageIsHandedOverAndConfirmedOnlyByTheNextCall(): void
    {
        /** @var \ArrayObject<int, string> $order */
        $order = new \ArrayObject();
        $events = [];
        $batches = [[$this->message(10, 'Hello Ada')], []];

        $this->gateway(static function (string $method, array $p) use (&$batches, $order): mixed {
            if ('getUpdates' !== $method) {
                return true;
            }
            if (isset($p['offset'])) {
                $order->append('confirmed');
            }

            return array_shift($batches) ?? [];
        })->listen(static function (InboundEvent $e) use (&$events, $order): void {
            $events[] = $e;
            $order->append('queued');
        }, $this->stopAfterPolls(2));

        self::assertSame('deleteWebhook', $this->methods()[0]);
        self::assertCount(1, $events);
        self::assertSame(['telegram', 'u10', '991', 'Léa Martin', '991', true, 'Hello Ada', null], [$events[0]->channel, $events[0]->dedupeKey, $events[0]->user->id, $events[0]->user->displayName, $events[0]->threadKey, $events[0]->direct, $events[0]->text, $events[0]->command]);
        self::assertArrayNotHasKey('offset', $this->calls[1][1], 'the first call confirms nothing');
        self::assertSame(11, $this->calls[2][1]['offset']);
        self::assertSame(['queued', 'confirmed'], $order->getArrayCopy(), 'an update is confirmed once it is queued, never before');
    }

    public function testCommandsAreNormalizedWhateverTheirSuffix(): void
    {
        $events = $this->heard([
            $this->message(1, '/start'),
            $this->message(2, '/start@ada_bot link'),
            $this->message(3, '/new'),
            $this->message(4, '/newsletter please'),
            $this->message(5, '/stop'),
        ]);

        self::assertSame([InboundEvent::COMMAND_START, InboundEvent::COMMAND_START, InboundEvent::COMMAND_NEW, null, InboundEvent::COMMAND_STOP], array_map(static fn (InboundEvent $e): ?string => $e->command, $events));
    }

    public function testADocumentOrAPhotoComesWithItsMessageEvenWithoutAText(): void
    {
        $events = $this->heard([
            $this->message(1, '', ['caption' => 'Sum this up', 'document' => ['file_id' => 'D1', 'file_name' => 'report.pdf', 'file_size' => 2048]]),
            $this->message(2, '', ['photo' => [['file_id' => 'small', 'file_size' => 100], ['file_id' => 'large', 'file_size' => 9000]]]),
        ]);

        self::assertSame(
            [['Sum this up', [['D1', 'report.pdf', 2048]]], ['', [['large', 'photo.jpg', 9000]]]],
            array_map(static fn (InboundEvent $e): array => [$e->text, array_map(static fn ($a): array => [$a->ref, $a->name, $a->size], $e->attachments)], $events),
        );
    }

    public function testAChatWithTopicsHasOneThreadPerTopic(): void
    {
        $events = $this->heard([$this->message(1, 'In a topic', ['is_topic_message' => true, 'message_thread_id' => 7])]);

        self::assertSame('991:7', $events[0]->threadKey);
    }

    public function testGroupsBotsAndEmptyMessagesAreNotHandedOver(): void
    {
        $events = $this->heard([
            $this->message(1, 'In a group', ['chat' => ['id' => -100, 'type' => 'supergroup']]),
            $this->message(2, 'From a bot', ['from' => ['id' => 5, 'is_bot' => true, 'first_name' => 'Bot']]),
            ['update_id' => 3, 'message' => ['message_id' => 3, 'from' => ['id' => 991, 'first_name' => 'Léa'], 'chat' => ['id' => 991, 'type' => 'private'], 'sticker' => []]],
            ['update_id' => 4, 'edited_message' => []],
            'garbage',
        ]);

        self::assertSame([], $events);
        self::assertSame(5, $this->lastOffset(), 'what is not handed over is confirmed all the same');
    }

    public function testAClickIsHandedOverThenAnsweredSoTheAppStopsWaiting(): void
    {
        $events = $this->heard([[
            'update_id' => 20,
            'callback_query' => ['id' => 'cb1', 'from' => ['id' => 991, 'first_name' => 'Léa'], 'data' => 'a:4:y:0123456789abcdef', 'message' => ['message_id' => 55, 'chat' => ['id' => 991, 'type' => 'private']]],
        ]]);

        self::assertSame([InboundKind::ACTION, 'u20', '991', 'a:4:y:0123456789abcdef', '55', true], [$events[0]->kind, $events[0]->dedupeKey, $events[0]->user->id, $events[0]->actionData, $events[0]->messageRef, $events[0]->direct]);
        self::assertContains(['answerCallbackQuery', ['callback_query_id' => 'cb1']], $this->calls);
    }

    public function testFloodControlAndAShortOutageAreWaitedOut(): void
    {
        $clock = new MockClock();
        $answers = [['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 9]], new \RuntimeException('down'), [$this->message(1, 'Hello')]];
        $events = [];

        $this->gateway(static function (string $method) use (&$answers): mixed {
            return 'getUpdates' === $method ? (array_shift($answers) ?? []) : true;
        }, $clock)->listen(static function (InboundEvent $e) use (&$events): void {
            $events[] = $e;
        }, $this->stopAfterPolls(3));

        self::assertCount(1, $events);
        self::assertSame(11, $clock->now()->getTimestamp() - (new MockClock())->now()->getTimestamp(), '9 s for the flood control, 2 s for the outage');
    }

    public function testALongOutageOrARefusalEndsTheListenerForItsSupervisorToPace(): void
    {
        $this->gateway(static fn (string $method): mixed => 'getUpdates' === $method ? new \RuntimeException('down') : true)->listen(static fn () => null, static fn (): bool => false);
        self::assertSame(5, \count(array_filter($this->methods(), static fn (string $m): bool => 'getUpdates' === $m)));

        $this->calls = [];
        $this->gateway(static fn (string $method): mixed => 'getUpdates' === $method ? ['ok' => false, 'error_code' => 409, 'description' => 'Conflict: terminated by other getUpdates request'] : true)->listen(static fn () => null, static fn (): bool => false);
        self::assertSame(['deleteWebhook', 'getUpdates'], $this->methods());
    }

    /**
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function message(int $updateId, string $text, array $over = []): array
    {
        return ['update_id' => $updateId, 'message' => $over + ['message_id' => $updateId, 'from' => ['id' => 991, 'is_bot' => false, 'first_name' => 'Léa', 'last_name' => 'Martin'], 'chat' => ['id' => 991, 'type' => 'private'], 'text' => $text]];
    }

    /**
     * @param list<mixed> $updates one batch, then nothing
     *
     * @return list<InboundEvent>
     */
    private function heard(array $updates): array
    {
        $batches = [$updates];
        $events = [];
        $this->gateway(static function (string $method) use (&$batches): mixed {
            return 'getUpdates' === $method ? (array_shift($batches) ?? []) : true;
        })->listen(static function (InboundEvent $e) use (&$events): void {
            $events[] = $e;
        }, $this->stopAfterPolls(2));

        return $events;
    }

    private function lastOffset(): ?int
    {
        $polls = array_values(array_filter($this->calls, static fn (array $c): bool => 'getUpdates' === $c[0]));

        return $polls[array_key_last($polls)][1]['offset'] ?? null;
    }

    private function stopAfterPolls(int $polls): \Closure
    {
        return fn (): bool => \count(array_filter($this->methods(), static fn (string $m): bool => 'getUpdates' === $m)) >= $polls;
    }

    private function gateway(callable $answer, ?MockClock $clock = null): TelegramGateway
    {
        return new TelegramGateway($this->client($answer), $clock ?? new MockClock(), new NullLogger());
    }
}
