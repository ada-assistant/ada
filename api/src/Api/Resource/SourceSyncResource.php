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

/**
 * The last read of a calendar or feed. `status` is `unknown` until the first read; `error` is a short
 * stable code ("HTTP 404", "unreachable", "invalid_document", "blocked_address").
 */
final readonly class SourceSyncResource
{
    public function __construct(
        /** @var 'ok'|'error'|'unknown' */
        public string $status,
        #[SerializedName('checked_at')]
        public ?string $checkedAt,
        public ?string $error,
        #[SerializedName('item_count')]
        public ?int $itemCount,
    ) {
    }
}
