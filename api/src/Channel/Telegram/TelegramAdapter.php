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

use App\Channel\ApprovalView;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelAttachmentSourceInterface;
use App\Channel\ChannelCapabilities;
use App\Channel\ChannelDialect;
use App\Channel\ExternalUser;
use App\Channel\InboundAttachment;
use App\Channel\RenderedReply;
use App\Channel\ThreadRef;

final readonly class TelegramAdapter implements ChannelAdapterInterface, ChannelAttachmentSourceInterface
{
    // "typing…" is shown for five seconds or less
    private const int TYPING_TTL_SECONDS = 4;

    public function __construct(private TelegramClient $client)
    {
    }

    public function name(): string
    {
        return TelegramClient::NAME;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            maxLength: 4096,
            dialect: ChannelDialect::HTML,
            nativeThreads: false,
            maxButtonData: 64,
            workingIndicatorTtl: self::TYPING_TTL_SECONDS,
            // a bot cannot read back what was written in a chat
            canFetchHistory: false,
        );
    }

    // nothing to edit later: the answer is a message of its own, announced by "typing…"
    public function startReply(ThreadRef $thread): ?string
    {
        $this->indicateWorking($thread);

        return null;
    }

    public function updateReply(ThreadRef $thread, string $handle, string $text): void
    {
    }

    public function finishReply(ThreadRef $thread, ?string $handle, RenderedReply $reply): void
    {
        $chat = TelegramChat::of($thread);

        foreach ($reply->chunks as $chunk) {
            $this->sendHtml($chat, $chunk);
        }
    }

    public function indicateWorking(ThreadRef $thread): void
    {
        $this->client->call('sendChatAction', TelegramChat::of($thread)->addressed(['action' => 'typing']));
    }

    // the private chat of a person has their own id; it only exists once they wrote to the bot
    public function downloadAttachment(InboundAttachment $attachment, int $maxBytes): string
    {
        return $this->client->downloadFile($attachment->ref, $maxBytes);
    }

    public function sendPrivately(ExternalUser $user, string $text): void
    {
        $this->client->call('sendMessage', ['chat_id' => (int) $user->id, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]]);
    }

    public function sendInThread(ThreadRef $thread, string $text): void
    {
        $this->client->call('sendMessage', TelegramChat::of($thread)->addressed(['text' => $text]));
    }

    public function askApproval(ThreadRef $thread, ApprovalView $approval): ?string
    {
        $message = $this->client->call('sendMessage', TelegramChat::of($thread)->addressed([
            'text' => $approval->question."\n\n".$approval->summary,
            'reply_markup' => ['inline_keyboard' => [[
                ['text' => $approval->allowLabel, 'callback_data' => $approval->allowData],
                ['text' => $approval->denyLabel, 'callback_data' => $approval->denyData],
            ]]],
        ]));

        return \is_array($message) && isset($message['message_id']) ? (string) $message['message_id'] : null;
    }

    // rewriting the message without a keyboard is what withdraws its buttons
    public function resolveApproval(ThreadRef $thread, string $messageRef, ApprovalView $approval): void
    {
        $this->client->call('editMessageText', [
            'chat_id' => TelegramChat::of($thread)->chatId,
            'message_id' => (int) $messageRef,
            'text' => $approval->question."\n\n".$approval->summary."\n\n".$approval->outcome,
        ]);
    }

    public function fetchContext(ThreadRef $thread, ?string $sinceRef): array
    {
        return [];
    }

    /**
     * One badly nested tag makes Telegram refuse the whole message: the text is then sent as it
     * reads, without formatting, rather than not at all.
     */
    private function sendHtml(TelegramChat $chat, string $html): void
    {
        $options = ['link_preview_options' => ['is_disabled' => true]];

        try {
            $this->client->call('sendMessage', $chat->addressed(['text' => $html, 'parse_mode' => 'HTML'] + $options));
        } catch (TelegramApiException $e) {
            if (!$e->isUnreadableFormatting()) {
                throw $e;
            }
            $this->client->call('sendMessage', $chat->addressed(['text' => html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5)] + $options));
        }
    }
}
