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

namespace App\Api\Resource;

use Symfony\Component\Serializer\Attribute\SerializedName;

final readonly class NotificationPageResource
{
    /**
     * @param list<NotificationResource> $notifications newest first
     * @param int                        $unread        every unread notification of the user, not only this page's
     */
    public function __construct(
        public array $notifications,
        #[SerializedName('has_more')]
        public bool $hasMore,
        public int $unread,
    ) {
    }
}
