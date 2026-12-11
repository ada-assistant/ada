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

/**
 * Payload of `DELETE /api/web/me`.
 */
final readonly class DeleteAccountRequest
{
    public function __construct(
        // required only from an account that has one: the controller decides
        public string $password = '',
    ) {
    }
}
