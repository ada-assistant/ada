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

final readonly class CalendarResource
{
    public function __construct(
        public ?int $id,
        public string $label,
        // the full URL is a secret capability link: only its host is ever returned
        #[SerializedName('url_host')]
        public ?string $urlHost,
        public SourceSyncResource $sync,
        #[SerializedName('created_at')]
        public string $createdAt,
    ) {
    }
}
