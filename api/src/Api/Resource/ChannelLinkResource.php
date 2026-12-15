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

// the account of a messaging app a link token would attach to the signed-in account
final readonly class ChannelLinkResource
{
    public function __construct(
        public string $channel,
        #[SerializedName('display_name')]
        public string $displayName,
    ) {
    }
}
