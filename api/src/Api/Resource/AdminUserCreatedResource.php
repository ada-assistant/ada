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

final readonly class AdminUserCreatedResource
{
    public function __construct(
        public AdminUserResource $user,
        // false when the welcome e-mail could not leave: the account exists, its owner was told nothing
        #[SerializedName('email_sent')]
        public bool $emailSent,
    ) {
    }
}
