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

final readonly class PushSubscriptionPayload
{
    /**
     * @param list<string> $supportedContentEncodings
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Url(protocols: ['https'], requireTld: false)]
        #[Assert\Length(max: 2000)]
        public string $endpoint,
        #[Assert\Valid]
        public PushSubscriptionKeys $keys,
        public array $supportedContentEncodings = ['aes128gcm', 'aesgcm'],
    ) {
    }
}
