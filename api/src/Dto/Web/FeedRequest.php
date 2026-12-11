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

/**
 * Payload of `POST /api/web/feeds` and `PUT /api/web/feeds/{id}`.
 */
final readonly class FeedRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 100)]
        public string $label,
        #[Assert\NotBlank]
        #[Assert\Length(max: 2048)]
        #[Assert\Url(protocols: ['https', 'http'], message: 'feed.form.url_invalid')]
        public string $url,
    ) {
    }
}
