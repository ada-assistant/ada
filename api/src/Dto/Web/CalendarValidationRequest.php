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

/** Payload of `POST /api/web/calendars/validate`: nothing is saved. */
final readonly class CalendarValidationRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Url(protocols: ['https', 'webcal'], message: 'calendar.form.url_invalid')]
        public string $url,
    ) {
    }
}
