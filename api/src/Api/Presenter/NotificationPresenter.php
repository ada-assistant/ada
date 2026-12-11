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

namespace App\Api\Presenter;

use App\Api\Resource\NotificationPageResource;
use App\Api\Resource\NotificationResource;
use App\Entity\Notification;
use App\Entity\User;
use App\Repository\NotificationRepository;

final readonly class NotificationPresenter
{
    private const int PAGE_SIZE = 30;

    public function __construct(
        private NotificationRepository $notifications,
    ) {
    }

    public function page(User $owner, bool $unreadOnly, ?int $before): NotificationPageResource
    {
        // one row over the page: cheaper than a second COUNT
        $rows = $this->notifications->findPage($owner, $unreadOnly, $before, self::PAGE_SIZE + 1);
        $hasMore = \count($rows) > self::PAGE_SIZE;

        return new NotificationPageResource(
            array_map($this->present(...), \array_slice($rows, 0, self::PAGE_SIZE)),
            $hasMore,
            $this->notifications->countUnreadByOwner($owner),
        );
    }

    private function present(Notification $notification): NotificationResource
    {
        return new NotificationResource(
            (int) $notification->getId(),
            $notification->getKind()->value,
            $notification->getTitle(),
            $notification->getBody(),
            $notification->getUrl(),
            $notification->getImportance()->value,
            $notification->isRead(),
            $notification->getCreatedAt()->format(\DATE_ATOM),
            $notification->getConversation()?->getUuid()->toRfc4122(),
        );
    }
}
