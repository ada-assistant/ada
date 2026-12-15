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

use App\Channel\InboundKind;
use App\Channel\Mattermost\MattermostWebhook;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class MattermostWebhookTest extends TestCase
{
    public function testAClickBecomesAnActionOfWhoeverClicked(): void
    {
        $webhook = new MattermostWebhook();
        $request = $this->request(['user_id' => 'user1', 'user_name' => 'lea', 'post_id' => 'post1', 'channel_id' => 'chan', 'team_id' => 't', 'context' => ['data' => 'a:4:y:0123456789abcdef']]);

        self::assertNull($webhook->handshake($request));
        self::assertTrue($webhook->verify($request), 'Mattermost signs nothing: the value of the button is the proof');
        $events = $webhook->parse($request);

        self::assertCount(1, $events);
        self::assertSame([InboundKind::ACTION, 'mattermost', 'user1', 'a:4:y:0123456789abcdef', 'post1'], [$events[0]->kind, $events[0]->channel, $events[0]->user->id, $events[0]->actionData, $events[0]->messageRef]);
        self::assertSame('{}', $webhook->acknowledge($request)->getContent());
    }

    public function testTheSameButtonClickedTwiceIsOneEvent(): void
    {
        $webhook = new MattermostWebhook();
        $payload = ['user_id' => 'user1', 'post_id' => 'post1', 'channel_id' => 'chan', 'context' => ['data' => 'a:4:y:0123456789abcdef']];

        self::assertSame($webhook->parse($this->request($payload))[0]->dedupeKey, $webhook->parse($this->request($payload))[0]->dedupeKey);
        self::assertNotSame(
            $webhook->parse($this->request($payload))[0]->dedupeKey,
            $webhook->parse($this->request(['context' => ['data' => 'a:4:n:fedcba9876543210']] + $payload))[0]->dedupeKey,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[TestWith([['post_id' => 'p', 'channel_id' => 'c', 'context' => ['data' => 'x']]])]
    #[TestWith([['user_id' => 'u', 'post_id' => 'p', 'channel_id' => 'c']])]
    #[TestWith([['user_id' => 'u', 'post_id' => 'p', 'channel_id' => 'c', 'context' => ['data' => ['nested']]]])]
    #[TestWith([['user_id' => '', 'post_id' => 'p', 'channel_id' => 'c', 'context' => ['data' => 'x']]])]
    public function testAnythingElseIsNotAClick(array $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MattermostWebhook()->parse($this->request($payload));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(array $payload): Request
    {
        return Request::create('/webhooks/channels/mattermost', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
