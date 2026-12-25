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

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * A chat model a type of provider is known to serve, as the draft of a "models" entry.
 */
final readonly class AdminProviderModelResource
{
    /**
     * @param array<string, mixed>|\stdClass $reasoning
     */
    public function __construct(
        public string $model,
        public bool $vision,
        // "static" where a tool list that grows would cost the provider's cache; null for the default
        #[SerializedName('tool_disclosure')]
        public ?string $toolDisclosure,
        // the proposed reasoning modes by name, empty for a model that does not think
        #[OA\Property(type: 'object', additionalProperties: true)]
        public array|\stdClass $reasoning,
    ) {
    }
}
