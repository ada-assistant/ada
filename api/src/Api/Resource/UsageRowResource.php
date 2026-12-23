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

final readonly class UsageRowResource
{
    /**
     * @param string     $key   what the line adds up: a user id (or `instance`, `deleted`), a model, a tier, a source, a month or a day
     * @param string     $label how to show it, empty when the client names it itself
     * @param float|null $cost  estimated, null when no model of the line has a price
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $model,
        #[SerializedName('input_tokens')]
        public int $inputTokens,
        #[SerializedName('output_tokens')]
        public int $outputTokens,
        #[SerializedName('cached_input_tokens')]
        public int $cachedInputTokens,
        #[SerializedName('weighted_input_tokens')]
        public int $weightedInputTokens,
        #[SerializedName('weighted_output_tokens')]
        public int $weightedOutputTokens,
        public int $units,
        public ?float $cost,
    ) {
    }
}
