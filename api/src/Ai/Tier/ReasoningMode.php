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

namespace App\Ai\Tier;

/**
 * One reasoning mode a model declares (the configuration "models.<name>.reasoning.<mode>"). Built only
 * by ReasoningModes.
 */
final readonly class ReasoningMode
{
    /**
     * @param array<string, mixed> $options merged over the model's base options at call time
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public array $options,
        public bool $isInternal,
        public bool $isDefault = false,
    ) {
    }
}
