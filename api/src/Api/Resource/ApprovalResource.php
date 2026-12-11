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

final readonly class ApprovalResource
{
    /**
     * @param array<string, mixed>|null $arguments
     */
    public function __construct(
        public ?int $id,
        #[SerializedName('tool_name')]
        public string $toolName,
        #[SerializedName('tool_label')]
        public string $toolLabel,
        #[SerializedName('arguments_summary')]
        public ?string $argumentsSummary,
        public ?array $arguments,
        public bool $sticky,
        #[SerializedName('created_at')]
        public ?string $createdAt,
    ) {
    }
}
