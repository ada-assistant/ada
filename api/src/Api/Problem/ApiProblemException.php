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

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A business error the client can act on: the `code` is stable and machine-readable, the `detail`
 * is meant for the user and is exposed as-is, even in production.
 */
final class ApiProblemException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        int $status,
        public readonly string $problemCode,
        string $detail = '',
        ?\Throwable $previous = null,
        array $headers = [],
    ) {
        parent::__construct($status, $detail, $previous, $headers);
    }
}
