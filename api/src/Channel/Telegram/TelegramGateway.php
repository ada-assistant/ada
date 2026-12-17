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

namespace App\Channel\Telegram;

use App\Channel\ChannelGatewayInterface;
use App\Channel\ChannelRateLimited;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\InboundEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Reads what people write to the bot by long polling: Telegram holds each call open until
 * something happens, and no public URL is needed. An update is confirmed to Telegram by the next
 * call, made only once the update is queued: a killed process gets it again.
 */
final readonly class TelegramGateway implements ChannelGatewayInterface
{
    private const int POLL_SECONDS = 25;
    // after that many failed calls in a row the process ends, and its supervisor paces the restarts
    private const int MAX_FAILURES = 5;

    public function __construct(
        private TelegramClient $client,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function name(): string
    {
        return TelegramClient::NAME;
    }

    public function listen(callable $emit, callable $shouldStop): void
    {
        // a webhook left by another setup would make every getUpdates fail
        $this->client->call('deleteWebhook');

        $offset = null;
        $failures = 0;
        while (!$shouldStop()) {
            try {
                $updates = $this->client->call('getUpdates', [
                    'timeout' => self::POLL_SECONDS,
                    'allowed_updates' => ['message', 'callback_query'],
                ] + (null === $offset ? [] : ['offset' => $offset]), self::POLL_SECONDS + 10);
                $failures = 0;
            } catch (ChannelRateLimited $e) {
                $this->clock->sleep(min(30, $e->retryAfterSeconds));
                continue;
            } catch (TelegramApiException $e) {
                // a revoked token, or another process polling the same bot: retrying at once cannot help
                $this->logger->error('Telegram refused to hand over updates.', ['code' => $e->errorCode, 'reason' => $e->description]);

                return;
            } catch (\RuntimeException $e) {
                if (++$failures >= self::MAX_FAILURES) {
                    $this->logger->warning('Telegram cannot be reached; the listener ends to be started again.', ['error' => $e->getMessage()]);

                    return;
                }
                $this->clock->sleep(2);
                continue;
            }

            foreach (\is_array($updates) ? $updates : [] as $update) {
                if (!\is_array($update) || !\is_int($update['update_id'] ?? null)) {
                    continue;
                }

                $event = $this->eventOf($update);
                if (null !== $event) {
                    $emit($event);
                }
                $this->acknowledgeClick($update);
                // confirmed by the next call, now that the update is queued
                $offset = $update['update_id'] + 1;
            }
        }
    }

    /**
     * @param array<string, mixed> $update
     */
    private function eventOf(array $update): ?InboundEvent
    {
        $key = 'u'.$update['update_id'];

        $click = $update['callback_query'] ?? null;
        if (\is_array($click)) {
            $message = \is_array($click['message'] ?? null) ? $click['message'] : null;
            $from = $this->userOf($click['from'] ?? null);
            if (null === $message || null === $from || !\is_string($click['data'] ?? null) || !\is_int($message['chat']['id'] ?? null)) {
                return null;
            }

            return InboundEvent::action(TelegramClient::NAME, $key, $from, $this->threadKeyOf($message), 'private' === ($message['chat']['type'] ?? null), $click['data'], (string) ($message['message_id'] ?? ''));
        }

        $message = $update['message'] ?? null;
        $from = \is_array($message) ? $this->userOf($message['from'] ?? null) : null;
        // groups come later: a bot only hears part of what is said there
        if (!\is_array($message) || null === $from || 'private' !== ($message['chat']['type'] ?? null) || !\is_int($message['chat']['id'] ?? null)) {
            return null;
        }

        $text = trim((string) ($message['text'] ?? ''));
        // what is written under a file
        $text = '' !== $text ? $text : trim((string) ($message['caption'] ?? ''));
        $files = self::filesOf($message);
        if ('' === $text && [] === $files) {
            return null;
        }

        $command = match (true) {
            1 === preg_match('#^/start(?:@\w+)?(?:\s|$)#', $text) => InboundEvent::COMMAND_START,
            1 === preg_match('#^/new(?:@\w+)?(?:\s|$)#', $text) => InboundEvent::COMMAND_NEW,
            1 === preg_match('#^/stop(?:@\w+)?(?:\s|$)#', $text) => InboundEvent::COMMAND_STOP,
            default => null,
        };

        return InboundEvent::message(TelegramClient::NAME, $key, $from, $this->threadKeyOf($message), true, $text, (string) ($message['message_id'] ?? ''), $command, $files);
    }

    /**
     * A document as it was sent, or a photo in the largest of the sizes Telegram made of it.
     *
     * @param array<string, mixed> $message
     *
     * @return list<InboundAttachment>
     */
    private static function filesOf(array $message): array
    {
        $files = [];
        $document = $message['document'] ?? null;
        if (\is_array($document) && \is_string($document['file_id'] ?? null)) {
            $files[] = new InboundAttachment($document['file_id'], (string) ($document['file_name'] ?? 'document'), \is_int($document['file_size'] ?? null) ? $document['file_size'] : null);
        }
        $photo = \is_array($message['photo'] ?? null) && [] !== $message['photo'] ? array_last($message['photo']) : null;
        if (\is_array($photo) && \is_string($photo['file_id'] ?? null)) {
            $files[] = new InboundAttachment($photo['file_id'], 'photo.jpg', \is_int($photo['file_size'] ?? null) ? $photo['file_size'] : null);
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function threadKeyOf(array $message): string
    {
        $topic = true === ($message['is_topic_message'] ?? false) && \is_int($message['message_thread_id'] ?? null) ? $message['message_thread_id'] : null;

        return TelegramChat::key((int) $message['chat']['id'], $topic);
    }

    // null for a bot: Ada never answers another program
    private function userOf(mixed $from): ?ExternalUser
    {
        if (!\is_array($from) || !\is_int($from['id'] ?? null) || true === ($from['is_bot'] ?? false)) {
            return null;
        }

        return new ExternalUser((string) $from['id'], trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')));
    }

    /**
     * Until a click is answered, the person's app shows it as loading. Nothing depends on it: a failure is not worth a retry.
     *
     * @param array<string, mixed> $update
     */
    private function acknowledgeClick(array $update): void
    {
        $id = $update['callback_query']['id'] ?? null;
        if (!\is_string($id)) {
            return;
        }

        try {
            $this->client->call('answerCallbackQuery', ['callback_query_id' => $id]);
        } catch (\RuntimeException) {
        }
    }
}
