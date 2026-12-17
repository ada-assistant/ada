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

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChannelLinkRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex('/^[A-Za-z0-9_-]{43}$/')]
        #[\SensitiveParameter]
        public string $token = '',
    ) {
    }
}
