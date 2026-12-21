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

final readonly class AdminUserListResource
{
    /**
     * @param list<AdminUserResource> $users
     */
    public function __construct(
        public array $users,
        #[SerializedName('quota_resets_at')]
        public string $quotaResetsAt,
    ) {
    }
}
