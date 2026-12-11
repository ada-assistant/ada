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
 * Payload of `POST /api/web/calendars` and `PUT /api/web/calendars/{id}`. The feed URL is a secret
 * capability link: it is never returned, so an update that leaves `url` out keeps the stored one.
 */
final readonly class CalendarRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 100)]
        public string $label,
        #[Assert\Url(protocols: ['https', 'webcal'], message: 'calendar.form.url_invalid')]
        public ?string $url = null,
    ) {
    }
}
