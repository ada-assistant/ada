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

use App\Channel\ApprovalView;
use App\Channel\ChannelDialect;
use App\Channel\ExternalUser;
use App\Channel\RenderedReply;
use App\Channel\Slack\SlackAdapter;
use App\Channel\ThreadRef;

final class SlackAdapterTest extends SlackTestCase
{
    private const string THREAD = 'D0LEA:1700000000.000100';

    public function testItDeclaresWhatSlackCanDo(): void
    {
        $capabilities = new SlackAdapter($this->client())->capabilities();

        self::assertSame([12000, ChannelDialect::MARKDOWN, true, 2000, null, true], [$capabilities->maxLength, $capabilities->dialect, $capabilities->nativeThreads, $capabilities->maxButtonData, $capabilities->workingIndicatorTtl, $capabilities->canFetchHistory]);
    }

    public function testThePlaceholderIsPostedInTheThreadThenReplacedByTheAnswerAsMarkdown(): void
    {
        $adapter = new SlackAdapter($this->client());
        $thread = new ThreadRef('slack', self::THREAD);

        $handle = $adapter->startReply($thread);
        $adapter->finishReply($thread, $handle, new RenderedReply(['**First** part, <!channel>.', 'Second part.']));

        self::assertSame(['chat.postMessage', 'chat.update', 'chat.postMessage'], $this->methods());
        self::assertSame(['channel' => 'D0LEA', 'thread_ts' => '1700000000.000100', 'text' => '_…_'], $this->calls[0][1]);
        self::assertSame(['channel' => 'D0LEA', 'ts' => $handle, 'markdown_text' => "**First** part, <\u{200B}!channel>."], $this->calls[1][1]);
        self::assertSame(['channel' => 'D0LEA', 'thread_ts' => '1700000000.000100', 'markdown_text' => 'Second part.'], $this->calls[2][1]);
        // markdown_text cannot be sent with text or blocks
        self::assertArrayNotHasKey('text', $this->calls[1][1]);
    }

    public function testAPrivateMessageOpensTheDirectMessageOfThatPerson(): void
    {
        new SlackAdapter($this->client())->sendPrivately(new ExternalUser('U0LEA'), 'Link: https://ada.example/channels/link?token=abc');

        self::assertSame(['conversations.open', 'chat.postMessage'], $this->methods());
        self::assertSame(['users' => 'U0LEA'], $this->calls[0][1]);
        self::assertSame('D0LEA', $this->calls[1][1]['channel']);
        self::assertArrayNotHasKey('thread_ts', $this->calls[1][1]);
        self::assertFalse($this->calls[1][1]['unfurl_links'], 'Slack must not fetch a single-use link to preview it');
    }

    public function testAnApprovalIsAskedWithTwoButtonsThenLosesThem(): void
    {
        $adapter = new SlackAdapter($this->client());
        $thread = new ThreadRef('slack', self::THREAD);
        $view = new ApprovalView('Approval required', "Delete a reminder\nid: <!channel>", 'Allow', 'Deny', 'a:4:y:0123456789abcdef', 'a:4:n:fedcba9876543210');

        $ref = $adapter->askApproval($thread, $view);

        $blocks = $this->calls[0][1]['blocks'];
        self::assertSame('plain_text', $blocks[0]['text']['type'], 'a tool argument is never read as markup');
        self::assertSame(
            [['allow', 'Allow', 'a:4:y:0123456789abcdef'], ['deny', 'Deny', 'a:4:n:fedcba9876543210']],
            array_map(static fn (array $b): array => [$b['action_id'], $b['text']['text'], $b['value']], $blocks[1]['elements']),
        );

        $adapter->resolveApproval($thread, (string) $ref, new ApprovalView('Approval required', 'Delete a reminder', 'Allow', 'Deny', 'x', 'y', 'Approved'));

        self::assertSame('chat.update', $this->calls[1][0]);
        self::assertSame($ref, $this->calls[1][1]['ts']);
        self::assertCount(1, $this->calls[1][1]['blocks'], 'the actions block is gone');
        self::assertStringEndsWith('Approved', $this->calls[1][1]['blocks'][0]['text']['text']);
    }

    public function testTheContextOfAThreadIsWhatPeopleWroteAfterTheLastMessageAlreadyRead(): void
    {
        $adapter = new SlackAdapter($this->client(static fn (string $method): ?array => 'conversations.replies' === $method ? ['messages' => [
            ['ts' => '1.1', 'user' => 'U1', 'text' => 'Seen last'],
            ['ts' => '1.2', 'bot_id' => 'B1', 'user' => self::BOT, 'text' => 'Ada herself'],
            ['ts' => '1.3', 'user' => 'U2', 'text' => 'New &amp; <https://example.com|linked>'],
            ['ts' => '1.4', 'user' => 'U2', 'text' => ''],
        ]] : null));

        $context = $adapter->fetchContext(new ThreadRef('slack', 'C1:1.0', false), '1.1');

        self::assertSame(['channel' => 'C1', 'ts' => '1.0', 'limit' => 200, 'oldest' => '1.1'], $this->calls[0][1]);
        self::assertSame([['1.3', 'U2', 'New & linked (https://example.com)']], array_map(static fn ($p): array => [$p->ref, $p->author->id, $p->text], $context));
    }
}
