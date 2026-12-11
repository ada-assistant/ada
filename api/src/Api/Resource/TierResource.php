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

final readonly class TierResource
{
    /**
     * @param list<ReasoningModeResource>|null $reasoning null when the model has no mode to choose from
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        #[SerializedName('is_default')]
        public bool $isDefault,
        public string $privacy,
        public ?array $reasoning,
        // whether the model reads images: what the upload button will key on
        public bool $vision = false,
        // private facts this tier cannot read for the current user: the welcome screen's lock counter
        #[SerializedName('withheld_private_fact_count')]
        public int $withheldPrivateFactCount = 0,
        // what the context guard lets one request weigh on this tier, null when it is off: the composer's gauge
        #[SerializedName('context_budget')]
        public ?int $contextBudget = null,
    ) {
    }
}
