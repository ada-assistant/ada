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

namespace App\Api\Problem;

final class ProblemCode
{
    public static function forStatus(int $status): string
    {
        return match (true) {
            400 === $status => 'bad_request',
            401 === $status => 'unauthenticated',
            403 === $status => 'forbidden',
            404 === $status => 'not_found',
            405 === $status => 'method_not_allowed',
            409 === $status => 'conflict',
            413 === $status => 'payload_too_large',
            415 === $status => 'unsupported_media_type',
            422 === $status => 'validation_failed',
            429 === $status => 'too_many_requests',
            $status >= 500 => 'server_error',
            default => 'error',
        };
    }
}
