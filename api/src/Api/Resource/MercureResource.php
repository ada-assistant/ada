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

final readonly class MercureResource
{
    /**
     * @param list<string> $topics   exact topics (`match=`)
     * @param list<string> $patterns URL patterns (`match_urlpattern=`)
     */
    public function __construct(
        #[SerializedName('hub_url')]
        public string $hubUrl,
        public array $topics,
        public array $patterns,
    ) {
    }
}
