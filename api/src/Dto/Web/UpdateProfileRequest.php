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

/**
 * Payload of `PATCH /api/web/me`: a field left out is left unchanged.
 */
final readonly class UpdateProfileRequest
{
    public function __construct(
        #[SerializedName('first_name')]
        #[Assert\Length(max: 100)]
        public ?string $firstName = null,
        #[SerializedName('last_name')]
        #[Assert\Length(max: 100)]
        public ?string $lastName = null,
        #[Assert\NotBlank(message: 'validator.email.required', allowNull: true)]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public ?string $email = null,
    ) {
    }
}
