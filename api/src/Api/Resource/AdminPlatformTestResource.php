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
 * The outcome of `GET <base_url>/v1/models` on a provider. Never what it answered: only whether it did.
 */
final readonly class AdminPlatformTestResource
{
    public function __construct(
        public bool $ok,
        // null when the provider could not be reached at all
        public ?int $status,
        #[SerializedName('duration_ms')]
        public int $durationMs,
        // how many models the provider lists, when it says
        public ?int $models,
    ) {
    }
}
