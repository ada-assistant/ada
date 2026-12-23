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
 * A type a provider can be of ("generic" is any OpenAI-compatible server, and knows no model).
 */
final readonly class AdminProviderTypeResource
{
    /**
     * @param list<AdminProviderModelResource> $models
     */
    public function __construct(
        public string $type,
        public string $label,
        // where its API answers when the entry gives no address; null when one has to be given
        #[SerializedName('base_url')]
        public ?string $baseUrl,
        #[SerializedName('accepts_base_url')]
        public bool $acceptsBaseUrl,
        // whether an image, audio or video model can be declared on it
        #[SerializedName('serves_media')]
        public bool $servesMedia,
        public array $models,
    ) {
    }
}
