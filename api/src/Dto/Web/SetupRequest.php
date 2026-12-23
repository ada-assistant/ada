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

final readonly class SetupRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public string $email = '',
        #[Assert\NotBlank(message: 'validator.password.required')]
        #[Assert\Length(min: 8, max: 4096, minMessage: 'validator.password.too_short')]
        public string $password = '',
        #[SerializedName('first_name')]
        #[Assert\Length(max: 255)]
        public string $firstName = '',
        #[SerializedName('last_name')]
        #[Assert\Length(max: 255)]
        public string $lastName = '',
        public string $token = '',
    ) {
    }
}
