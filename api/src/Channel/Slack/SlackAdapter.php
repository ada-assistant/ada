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

namespace App\Channel\Slack;

use App\Channel\ApprovalView;
use App\Channel\ChannelAdapterInterface;
use App\Channel\ChannelCapabilities;
use App\Channel\ExternalPost;
use App\Channel\ExternalUser;
use App\Channel\RenderedReply;
use App\Channel\ThreadRef;

final readonly class SlackAdapter implements ChannelAdapterInterface
{
    // what `markdown_text` holds; plain `text` stops at 4,000 on an update
    private const int MAX_MARKDOWN_LENGTH = 12000;
    private const string PLACEHOLDER = '_…_';

    public function __construct(private SlackClient $client)
    {
    }

    public function name(): string
    {
        return SlackClient::NAME;
    }

    public function capabilities(): ChannelCapabilities
    {
        // the placeholder is the "working" sign: a status call would need the app declared as an agent
        return new ChannelCapabilities(maxLength: self::MAX_MARKDOWN_LENGTH, maxButtonData: 2000, canFetchHistory: true);
    }

    public function startReply(ThreadRef $thread): ?string
    {
        $ts = $this->client->call('chat.postMessage', SlackThread::of($thread)->addressed(['text' => self::PLACEHOLDER]))['ts'] ?? null;

        return \is_string($ts) ? $ts : null;
    }

    public function updateReply(ThreadRef $thread, string $handle, string $text): void
    {
        $this->client->call('chat.update', ['channel' => SlackThread::of($thread)->channel, 'ts' => $handle, 'markdown_text' => SlackText::quiet($text)]);
    }

    public function finishReply(ThreadRef $thread, ?string $handle, RenderedReply $reply): void
    {
        $where = SlackThread::of($thread);

        foreach ($reply->chunks as $i => $chunk) {
            if (0 === $i && null !== $handle) {
                $this->client->call('chat.update', ['channel' => $where->channel, 'ts' => $handle, 'markdown_text' => SlackText::quiet($chunk)]);
            } else {
                $this->client->call('chat.postMessage', $where->addressed(['markdown_text' => SlackText::quiet($chunk)]));
            }
        }
    }

    public function indicateWorking(ThreadRef $thread): void
    {
    }

    public function sendPrivately(ExternalUser $user, string $text): void
    {
        $channel = $this->client->call('conversations.open', ['users' => $user->id])['channel']['id'] ?? null;
        if (!\is_string($channel)) {
            throw new \RuntimeException('Slack opened a direct message without a channel.');
        }

        $this->client->call('chat.postMessage', ['channel' => $channel, 'text' => $text, 'unfurl_links' => false]);
    }

    public function sendInThread(ThreadRef $thread, string $text): void
    {
        $this->client->call('chat.postMessage', SlackThread::of($thread)->addressed(['text' => $text]));
    }

    public function askApproval(ThreadRef $thread, ApprovalView $approval): ?string
    {
        $button = static fn (string $id, string $label, string $data, ?string $style): array => [
            'type' => 'button',
            'action_id' => $id,
            'text' => ['type' => 'plain_text', 'text' => mb_substr($label, 0, 75)],
            'value' => $data,
        ] + (null === $style ? [] : ['style' => $style]);

        $ts = $this->client->call('chat.postMessage', SlackThread::of($thread)->addressed([
            // what a notification and a screen reader show
            'text' => $approval->question,
            'blocks' => [
                $this->section($approval, null),
                ['type' => 'actions', 'elements' => [
                    $button('allow', $approval->allowLabel, $approval->allowData, 'primary'),
                    $button('deny', $approval->denyLabel, $approval->denyData, null),
                ]],
            ],
        ]))['ts'] ?? null;

        return \is_string($ts) ? $ts : null;
    }

    // the same message without its actions block
    public function resolveApproval(ThreadRef $thread, string $messageRef, ApprovalView $approval): void
    {
        $this->client->call('chat.update', [
            'channel' => SlackThread::of($thread)->channel,
            'ts' => $messageRef,
            'text' => $approval->question.' — '.$approval->outcome,
            'blocks' => [$this->section($approval, $approval->outcome)],
        ]);
    }

    public function fetchContext(ThreadRef $thread, ?string $sinceRef): array
    {
        $where = SlackThread::of($thread);
        $messages = $this->client->call('conversations.replies', ['channel' => $where->channel, 'ts' => $where->ts, 'limit' => 200] + (null === $sinceRef ? [] : ['oldest' => $sinceRef]))['messages'] ?? [];

        $posts = [];
        foreach (\is_array($messages) ? $messages : [] as $message) {
            // people only: Ada's own answers are already in the conversation
            if (!\is_array($message) || isset($message['bot_id']) || !\is_string($message['user'] ?? null) || !\is_string($message['ts'] ?? null) || $message['ts'] === $sinceRef) {
                continue;
            }
            $text = SlackText::incoming((string) ($message['text'] ?? ''), '');
            if ('' !== $text) {
                $posts[] = new ExternalPost($message['ts'], new ExternalUser($message['user']), $text);
            }
        }

        return $posts;
    }

    /**
     * @return array<string, mixed>
     */
    private function section(ApprovalView $approval, ?string $outcome): array
    {
        // plain_text: nothing in a tool's arguments is read as markup or as a mention
        $text = trim($approval->question."\n".$approval->summary.(null === $outcome ? '' : "\n\n".$outcome));

        return ['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => mb_substr($text, 0, 3000)]];
    }
}
