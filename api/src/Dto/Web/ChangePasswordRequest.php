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

final readonly class ChangePasswordRequest
{
    public function __construct(
        // required only from an account that has a password: the controller decides
        #[SerializedName('current_password')]
        public string $currentPassword = '',
        #[Assert\NotBlank(message: 'validator.password.required')]
        #[Assert\Length(min: 8, minMessage: 'validator.password.too_short')]
        public string $password = '',
    ) {
    }
}
