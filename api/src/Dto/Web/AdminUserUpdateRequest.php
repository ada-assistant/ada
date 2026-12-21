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
 * Payload of `PATCH /api/web/admin/users/{id}`: a field left out is left unchanged.
 */
final readonly class AdminUserUpdateRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'validator.email.required', allowNull: true)]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public ?string $email = null,
        #[SerializedName('first_name')]
        #[Assert\Length(max: 100)]
        public ?string $firstName = null,
        #[SerializedName('last_name')]
        #[Assert\Length(max: 100)]
        public ?string $lastName = null,
        #[SerializedName('is_admin')]
        public ?bool $isAdmin = null,
        #[SerializedName('input_quota')]
        #[Assert\PositiveOrZero]
        public ?int $inputQuota = null,
        #[SerializedName('output_quota')]
        #[Assert\PositiveOrZero]
        public ?int $outputQuota = null,
    ) {
    }
}
