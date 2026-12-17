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

use App\Channel\ChannelRateLimited;
use App\Channel\Telegram\TelegramApiException;

final class TelegramClientTest extends TelegramTestCase
{
    public function testACallReturnsTelegramsResult(): void
    {
        $result = $this->client(static fn (): array => ['message_id' => 7])->call('sendMessage', ['chat_id' => 1, 'text' => 'Hi']);

        self::assertSame(['message_id' => 7], $result);
        self::assertSame([['sendMessage', ['chat_id' => 1, 'text' => 'Hi']]], $this->calls);
    }

    public function testFloodControlSaysForHowLong(): void
    {
        $client = $this->client(static fn (): array => ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 12', 'parameters' => ['retry_after' => 12]]);

        try {
            $client->call('sendMessage');
            self::fail('A 429 is a rate limit.');
        } catch (ChannelRateLimited $e) {
            self::assertSame(12, $e->retryAfterSeconds);
        }
    }

    public function testARefusalCarriesTelegramsCodeAndReason(): void
    {
        $client = $this->client(static fn (): array => ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities: Unclosed start tag"]);

        try {
            $client->call('sendMessage');
            self::fail('A refusal is an exception.');
        } catch (TelegramApiException $e) {
            self::assertSame(400, $e->errorCode);
            self::assertTrue($e->isUnreadableFormatting());
        }
    }

    // the token is in every URL: neither the message nor a previous exception may repeat one
    public function testNoFailureEverRepeatsTheToken(): void
    {
        $unreachable = $this->client(static fn (): \Throwable => new \RuntimeException('down'));
        try {
            $unreachable->call('getUpdates');
            self::fail('A transport failure is an exception.');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        $refused = $this->client(static fn (): array => ['ok' => false, 'error_code' => 404, 'description' => 'Not Found: /bot'.self::TOKEN.'/oops']);
        try {
            $refused->call('oops');
            self::fail('A refusal is an exception.');
        } catch (TelegramApiException $e) {
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }
}
