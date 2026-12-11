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

/** `error` is the short stable code of a failed read ("HTTP 404", "unreachable", "invalid_document", "blocked_address"). */
final readonly class CalendarValidationResource
{
    public function __construct(
        public bool $valid,
        #[SerializedName('upcoming_count')]
        public int $upcomingCount,
        public ?string $error,
    ) {
    }
}
