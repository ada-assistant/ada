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

use App\Channel\ApprovalView;
use App\Channel\ExternalUser;
use App\Channel\Mattermost\MattermostAdapter;
use App\Channel\RenderedReply;
use App\Channel\ThreadRef;
use App\Http\AppUrl;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

final class MattermostAdapterTest extends MattermostTestCase
{
    private const string THREAD = 'chan:root';

    public function testThePlaceholderIsPostedInTheThreadThenReplacedByTheAnswer(): void
    {
        $adapter = $this->adapter();
        $thread = new ThreadRef('mattermost', self::THREAD);

        $handle = $adapter->startReply($thread);
        $adapter->finishReply($thread, $handle, new RenderedReply(['First part.', 'Second part.']));

        self::assertSame(['POST /posts', 'PUT /posts/'.$handle.'/patch', 'POST /posts'], $this->calls());
        self::assertSame(['channel_id' => 'chan', 'message' => '_…_', 'root_id' => 'root'], $this->requests[0]['body']);
        self::assertSame(['message' => 'First part.'], $this->requests[1]['body']);
        self::assertSame(['channel_id' => 'chan', 'message' => 'Second part.', 'root_id' => 'root'], $this->requests[2]['body']);
    }

    public function testAnAnswerWithoutPlaceholderIsPostedInTheThread(): void
    {
        $this->adapter()->finishReply(new ThreadRef('mattermost', self::THREAD), null, new RenderedReply(['Hi.']));

        self::assertSame(['POST /posts'], $this->calls());
        self::assertSame('root', $this->requests[0]['body']['root_id']);
    }

    // the text comes from a model that other people may have fed
    public function testAnAnswerCannotNotifyAWholeChannel(): void
    {
        $this->adapter()->finishReply(new ThreadRef('mattermost', self::THREAD), null, new RenderedReply(['Hey @channel, @All and @here: mail me at bob@here.example, @léa.']));

        $sent = $this->requests[0]['body']['message'];
        self::assertStringNotContainsString('@channel', $sent);
        self::assertStringNotContainsString('@All', $sent);
        self::assertStringNotContainsString(' @here', $sent);
        self::assertStringContainsString("@\u{200B}channel", $sent);
        self::assertStringContainsString('@léa', $sent, 'a person can still be named');
    }

    public function testCapabilitiesComeFromTheServerAndAreAskedOnce(): void
    {
        $adapter = $this->adapter();

        $first = $adapter->capabilities();
        $second = $adapter->capabilities();

        self::assertSame([20000, 20000], [$first->maxLength, $second->maxLength]);
        self::assertTrue($first->canFetchHistory);
        self::assertSame(4, $first->workingIndicatorTtl);
        self::assertSame(['GET /config/client?format=old'], $this->calls());
    }

    public function testWorkingIsShownAsTheBotTypingInTheThread(): void
    {
        $this->adapter()->indicateWorking(new ThreadRef('mattermost', self::THREAD));

        self::assertSame(['GET /users/me', 'POST /users/'.self::BOT.'/typing'], $this->calls());
        self::assertSame(['channel_id' => 'chan', 'parent_id' => 'root'], $this->requests[1]['body']);
    }

    public function testAPrivateMessageOpensTheDirectChannelOfThatPerson(): void
    {
        $this->adapter()->sendPrivately(new ExternalUser('user1'), 'Link: https://ada.example/channels/link?token=abc');

        self::assertSame(['GET /users/me', 'POST /channels/direct', 'POST /posts'], $this->calls());
        self::assertSame([self::BOT, 'user1'], $this->requests[1]['body']);
        self::assertSame('dmchannel', $this->requests[2]['body']['channel_id']);
        self::assertSame('', $this->requests[2]['body']['root_id']);
    }

    public function testAnApprovalIsAskedWithTwoButtonsThatCallAdaBack(): void
    {
        $adapter = $this->adapter();
        $view = new ApprovalView('Approval required', "Delete a reminder\nid: 4", 'Allow', 'Deny', 'a:4:y:0123456789abcdef', 'a:4:n:fedcba9876543210');

        $ref = $adapter->askApproval(new ThreadRef('mattermost', self::THREAD), $view);

        $attachment = $this->requests[0]['body']['props']['attachments'][0];
        self::assertSame('Approval required', $attachment['title']);
        self::assertSame("Delete a reminder\nid: 4", $attachment['text']);
        self::assertSame(
            [
                ['allow', 'Allow', 'https://ada.example/webhooks/channels/mattermost', ['data' => 'a:4:y:0123456789abcdef']],
                ['deny', 'Deny', 'https://ada.example/webhooks/channels/mattermost', ['data' => 'a:4:n:fedcba9876543210']],
            ],
            array_map(static fn (array $a): array => [$a['id'], $a['name'], $a['integration']['url'], $a['integration']['context']], $attachment['actions']),
        );

        $adapter->resolveApproval(new ThreadRef('mattermost', self::THREAD), $ref, new ApprovalView('Approval required', "Delete a reminder\nid: 4", 'Allow', 'Deny', 'x', 'y', 'Approved'));

        $resolved = $this->requests[1]['body']['props']['attachments'][0];
        self::assertArrayNotHasKey('actions', $resolved, 'the buttons are gone');
        self::assertStringEndsWith('**Approved**', $resolved['text']);
    }

    public function testTheContextOfAThreadIsWhatPeopleWroteAfterTheLastPostAlreadyRead(): void
    {
        $post = static fn (string $id, int $at, string $user, string $message, string $type = ''): array => ['id' => $id, 'create_at' => $at, 'user_id' => $user, 'channel_id' => 'chan', 'root_id' => 'root', 'message' => $message, 'type' => $type];
        $adapter = $this->adapter(static fn (string $method, string $path): ?array => match (true) {
            str_ends_with($path, '/thread') => ['posts' => [
                'p1' => $post('p1', 1, 'u1', 'Before'),
                'p2' => $post('p2', 2, 'u2', 'Seen last'),
                'p3' => $post('p3', 3, self::BOT, 'Ada herself'),
                'p4' => $post('p4', 4, 'u1', '', 'system_join_channel'),
                'p5' => $post('p5', 5, 'u2', 'New one'),
            ]],
            '/users/ids' === $path => [
                ['id' => 'u1', 'username' => 'lea', 'first_name' => 'Léa', 'last_name' => 'Martin'],
                ['id' => 'u2', 'username' => 'tom', 'first_name' => '', 'last_name' => '', 'nickname' => ''],
            ],
            default => null,
        });

        $context = $adapter->fetchContext(new ThreadRef('mattermost', self::THREAD, false), 'p2');

        self::assertSame([['p5', 'u2', 'tom', 'New one']], array_map(static fn ($p): array => [$p->ref, $p->author->id, $p->author->displayName, $p->text], $context));
        self::assertSame(['u2'], array_last($this->requests)['body'], 'only the names of who is quoted are asked');

        $whole = $adapter->fetchContext(new ThreadRef('mattermost', self::THREAD, false), null);
        self::assertSame(['Léa Martin', 'tom', 'tom'], array_map(static fn ($p): string => $p->author->displayName, $whole), 'the whole thread without a cursor');
        self::assertCount(3, $adapter->fetchContext(new ThreadRef('mattermost', self::THREAD, false), 'deleted'), 'and when the cursor is gone');
    }

    private function adapter(?callable $answer = null): MattermostAdapter
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'ada.example', scheme: 'https'));

        return new MattermostAdapter($this->client($answer), new AppUrl($router), new ArrayAdapter());
    }
}
