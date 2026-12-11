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

use Symfony\Component\Validator\Constraints as Assert;

final readonly class TotpCodeRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'validator.totp.required')]
        #[Assert\Length(max: 32)]
        public string $code = '',
    ) {
    }
}
