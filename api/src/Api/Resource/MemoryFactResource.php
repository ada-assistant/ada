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

final readonly class MemoryFactResource
{
    public function __construct(
        public ?int $id,
        public string $content,
        public string $privacy,
        // inferred from several conversations, not said by the user
        public bool $derived = false,
        // when the user said it, else when it was stored
        #[SerializedName('learned_at')]
        public ?string $learnedAt = null,
    ) {
    }
}
