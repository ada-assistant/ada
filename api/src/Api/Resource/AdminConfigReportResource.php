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
 * What the stored configuration amounts to once resolved (App\Config\ConfigReport).
 */
final readonly class AdminConfigReportResource
{
    /**
     * @param list<AdminConfigTierResource> $tiers
     * @param list<string>                  $warnings
     * @param list<string>                  $knownChannels messaging apps this version can be set up with
     * @param list<string>                  $knownTools    what a model may be kept from using
     */
    public function __construct(
        // a stored document this version refuses: nothing else is resolved then
        public ?string $error,
        public array $tiers,
        #[SerializedName('memory_model')]
        public ?string $memoryModel,
        public array $warnings,
        #[SerializedName('known_channels')]
        public array $knownChannels,
        #[SerializedName('known_tools')]
        public array $knownTools,
    ) {
    }
}
