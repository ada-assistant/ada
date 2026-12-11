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

use App\Api\Presenter\NotificationPresenter;
use App\Api\Resource\NotificationPageResource;
use App\Entity\Conversation;
use App\Entity\Notification;
use App\Entity\User;
use App\Mercure\UserEventPublisher;
use App\Repository\ConversationRepository;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The inbox. Every write publishes the counter only when it changed something, so a client that
 * marks read on an event never makes the two bounce off each other.
 */
#[Route('/api/web/notifications', name: 'api_web_notifications_', defaults: ['_format' => 'json'])]
final class NotificationController extends AbstractController
{
    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly ConversationRepository $conversations,
        private readonly UserEventPublisher $events,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Response(response: 200, description: 'A page of the inbox, newest first; `before` is the id of the last row already shown', content: new OA\JsonContent(ref: new Model(type: NotificationPageResource::class)))]
    public function list(
        NotificationPresenter $presenter,
        #[CurrentUser] User $user,
        #[MapQueryParameter] bool $unread = false,
        #[MapQueryParameter(filter: \FILTER_VALIDATE_INT, options: ['min_range' => 1])] ?int $before = null,
    ): JsonResponse {
        return $this->json($presenter->page($user, $unread, $before));
    }

    #[Route('/read-all', name: 'read_all', methods: ['POST'])]
    #[OA\Response(response: 204, description: 'Every notification is marked read, with the conversations they point at')]
    public function readAll(#[CurrentUser] User $user): void
    {
        $conversations = $this->notifications->findConversationsOfUnread($user);

        if ($this->notifications->markAllRead($user) > 0) {
            $this->events->notification($user);
        }

        array_map($this->readConversation(...), $conversations);
    }

    #[Route('/{id}/read', name: 'read', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('OWNER', 'notification')]
    #[OA\Response(response: 204, description: 'The notification is marked read, with the conversation it points at')]
    public function read(Notification $notification, #[CurrentUser] User $user): void
    {
        if ($this->notifications->markRead($notification) > 0) {
            $this->events->notification($user);
        }

        if (null !== $conversation = $notification->getConversation()) {
            $this->readConversation($conversation);
        }
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[IsGranted('OWNER', 'notification')]
    #[OA\Response(response: 204, description: 'The notification is deleted')]
    public function delete(Notification $notification, #[CurrentUser] User $user): void
    {
        $wasUnread = !$notification->isRead();

        $this->em->remove($notification);
        $this->em->flush();

        if ($wasUnread) {
            $this->events->notification($user);
        }
    }

    private function readConversation(Conversation $conversation): void
    {
        if (!$conversation->isUnread()) {
            return;
        }

        $conversation->markRead();
        $this->conversations->persistReadMark($conversation);
        $this->events->conversationActivity($conversation, false);
    }
}
