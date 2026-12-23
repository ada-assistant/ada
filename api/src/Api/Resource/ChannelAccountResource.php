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

final readonly class ChannelAccountResource
{
    public function __construct(
        public int $id,
        // the platform, as named in the "channels" section of the configuration
        public string $channel,
        #[SerializedName('display_name')]
        public string $displayName,
        #[SerializedName('linked_at')]
        public string $linkedAt,
        // false when the platform is no longer set up: the account is kept but nothing reaches it
        public bool $active,
        // whether notifications are also sent there, in private
        public bool $notifications,
    ) {
    }
}
