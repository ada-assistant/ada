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

namespace App\Dto\Web;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Payload of `PATCH /api/web/devices/{id}/settings`: what the account owner lets a device do.
 * `full` is deliberately not accepted — every write-capable local tool clears a human.
 */
final readonly class DeviceSettingsRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['read_only', 'always_ask'])]
        public ?string $trust = null,
        #[SerializedName('allow_public_tiers')]
        public ?bool $allowPublicTiers = null,
    ) {
    }

    #[Assert\Callback]
    public function requireASetting(ExecutionContextInterface $context): void
    {
        if (null === $this->trust && null === $this->allowPublicTiers) {
            $context->buildViolation('Send at least one setting.')->atPath('trust')->addViolation();
        }
    }
}
