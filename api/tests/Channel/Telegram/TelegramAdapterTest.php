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

use App\Channel\ApprovalView;
use App\Channel\ChannelDialect;
use App\Channel\ExternalUser;
use App\Channel\RenderedReply;
use App\Channel\Telegram\TelegramAdapter;
use App\Channel\ThreadRef;

final class TelegramAdapterTest extends TelegramTestCase
{
    public function testItDeclaresWhatTelegramCanDo(): void
    {
        $capabilities = new TelegramAdapter($this->client())->capabilities();

        self::assertSame([4096, ChannelDialect::HTML, false, 64, false], [$capabilities->maxLength, $capabilities->dialect, $capabilities->nativeThreads, $capabilities->maxButtonData, $capabilities->canFetchHistory]);
    }

    public function testAnAnswerIsAnnouncedByTypingThenSentAsHtmlMessages(): void
    {
        $adapter = new TelegramAdapter($this->client());
        $thread = new ThreadRef('telegram', '42');

        self::assertNull($adapter->startReply($thread));
        $adapter->finishReply($thread, null, new RenderedReply(['<b>First</b>', 'Second']));

        self::assertSame(['sendChatAction', 'sendMessage', 'sendMessage'], $this->methods());
        self::assertSame(['chat_id' => 42, 'action' => 'typing'], $this->calls[0][1]);
        self::assertSame(['chat_id' => 42, 'text' => '<b>First</b>', 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]], $this->calls[1][1]);
    }

    public function testAChatWithTopicsIsAnsweredInItsTopic(): void
    {
        new TelegramAdapter($this->client())->finishReply(new ThreadRef('telegram', '42:7'), null, new RenderedReply(['Hi']));

        self::assertSame([42, 7], [$this->calls[0][1]['chat_id'], $this->calls[0][1]['message_thread_id']]);
    }

    public function testHtmlTelegramCannotReadIsSentAgainAsPlainTextRatherThanLost(): void
    {
        $adapter = new TelegramAdapter($this->client(static fn (string $method, array $p): mixed => isset($p['parse_mode'])
            ? ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't parse entities: Unmatched end tag"]
            : ['message_id' => 1]));

        $adapter->finishReply(new ThreadRef('telegram', '42'), null, new RenderedReply(['<b>1 &lt; 2</i> &amp; done']));

        self::assertSame(['sendMessage', 'sendMessage'], $this->methods());
        self::assertSame('1 < 2 & done', $this->calls[1][1]['text']);
        self::assertArrayNotHasKey('parse_mode', $this->calls[1][1]);
    }

    public function testAnotherRefusalIsNotSwallowed(): void
    {
        $adapter = new TelegramAdapter($this->client(static fn (): array => ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user']));

        $this->expectExceptionMessage('bot was blocked by the user');
        $adapter->finishReply(new ThreadRef('telegram', '42'), null, new RenderedReply(['Hi']));
    }

    public function testAPrivateMessageGoesToThePersonsOwnChat(): void
    {
        new TelegramAdapter($this->client())->sendPrivately(new ExternalUser('991'), 'Link: https://ada.example/channels/link?token=abc');

        self::assertSame(991, $this->calls[0][1]['chat_id']);
        self::assertArrayNotHasKey('parse_mode', $this->calls[0][1], 'a link is sent as it is, never parsed');
    }

    public function testAnApprovalIsAskedWithAnInlineKeyboardThenRewrittenWithoutIt(): void
    {
        $adapter = new TelegramAdapter($this->client(static fn (): array => ['message_id' => 55]));
        $thread = new ThreadRef('telegram', '42');
        $view = new ApprovalView('Approval required', 'Delete a reminder', 'Allow', 'Deny', 'a:4:y:0123456789abcdef', 'a:4:n:fedcba9876543210');

        $ref = $adapter->askApproval($thread, $view);

        self::assertSame('55', $ref);
        self::assertSame(
            [[['text' => 'Allow', 'callback_data' => 'a:4:y:0123456789abcdef'], ['text' => 'Deny', 'callback_data' => 'a:4:n:fedcba9876543210']]],
            $this->calls[0][1]['reply_markup']['inline_keyboard'],
        );

        $adapter->resolveApproval($thread, $ref, new ApprovalView('Approval required', 'Delete a reminder', 'Allow', 'Deny', 'x', 'y', 'Denied'));

        self::assertSame('editMessageText', $this->calls[1][0]);
        self::assertSame([42, 55], [$this->calls[1][1]['chat_id'], $this->calls[1][1]['message_id']]);
        self::assertStringEndsWith('Denied', $this->calls[1][1]['text']);
        self::assertArrayNotHasKey('reply_markup', $this->calls[1][1]);
    }
}
