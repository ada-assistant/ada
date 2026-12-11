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

namespace App\Controller\Api\Web;

use App\Dto\PushSubscriptionPayload;
use App\Dto\PushUnsubscribePayload;
use App\Entity\User;
use App\Entity\UserPushSubscription;
use App\Repository\UserPushSubscriptionRepository;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Attribute\MapRequestHeader;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/web/push', name: 'api_web_push_', defaults: ['_format' => 'json'])]
final class PushController extends AbstractController
{
    public function __construct(private readonly UserPushSubscriptionRepository $repository)
    {
    }

    #[Route('/subscribe', name: 'subscribe', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The browser is subscribed; replaying the same endpoint refreshes its keys')]
    public function subscribe(
        #[MapRequestPayload] PushSubscriptionPayload $payload,
        #[CurrentUser] User $user,
        #[MapRequestHeader('User-Agent')] ?string $userAgent = null,
    ): void {
        $this->repository->save(
            (new UserPushSubscription())
                ->setUser($user)
                ->setEndpoint($payload->endpoint)
                ->setP256dh($payload->keys->p256dh)
                ->setAuth($payload->keys->auth)
                ->setContentEncodings($payload->supportedContentEncodings)
                ->setUserAgent($userAgent),
        );
    }

    #[Route('/unsubscribe', name: 'unsubscribe', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'The user\'s own subscription for that endpoint is removed, if any')]
    public function unsubscribe(#[MapRequestPayload] PushUnsubscribePayload $payload, #[CurrentUser] User $user): void
    {
        $this->repository->removeByEndpoint($payload->endpoint, $user);
    }
}
