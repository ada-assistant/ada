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

namespace App\Channel\Mattermost;

use App\Channel\ChannelWebhookInterface;
use App\Channel\ExternalUser;
use App\Channel\InboundEvent;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where Mattermost posts the click of a button. Mattermost signs nothing: the value of the button
 * is its own proof (ApprovalButtonToken), and who clicked is checked against the owner afterwards.
 * Messages never come this way: they are read on the WebSocket.
 */
final readonly class MattermostWebhook implements ChannelWebhookInterface
{
    public function name(): string
    {
        return MattermostClient::NAME;
    }

    public function handshake(Request $request): ?Response
    {
        return null;
    }

    public function verify(Request $request): bool
    {
        return true;
    }

    public function parse(Request $request): array
    {
        $payload = $request->toArray();
        $userId = $payload['user_id'] ?? null;
        $postId = $payload['post_id'] ?? null;
        $channelId = $payload['channel_id'] ?? null;
        $data = $payload['context']['data'] ?? null;
        if (!\is_string($userId) || !\is_string($postId) || !\is_string($channelId) || !\is_string($data) || '' === $userId) {
            throw new \InvalidArgumentException('Not the click of a Mattermost button.');
        }

        // the same button clicked twice is one decision
        return [InboundEvent::action(MattermostClient::NAME, 'click|'.$postId.'|'.$data, new ExternalUser($userId, (string) ($payload['user_name'] ?? '')), MattermostThread::key($channelId, $postId), true, $data, $postId)];
    }

    public function acknowledge(Request $request): Response
    {
        // an empty answer leaves the post as it is: the buttons go once the decision is recorded
        return new JsonResponse(new \stdClass());
    }
}
