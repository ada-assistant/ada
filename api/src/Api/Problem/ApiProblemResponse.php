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

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the security handlers only: they return a Response and cannot throw, so they cannot reach the
 * serializer's problem rendering. Everywhere else, throw an ApiProblemException.
 */
final class ApiProblemResponse
{
    /**
     * @param array<string, string> $headers
     */
    public static function create(int $status, string $code, ?string $detail = null, array $headers = []): JsonResponse
    {
        $response = new JsonResponse([
            'type' => 'https://tools.ietf.org/html/rfc2616#section-10',
            'title' => 'An error occurred',
            'status' => $status,
            'detail' => $detail ?? Response::$statusTexts[$status] ?? 'Error',
            'code' => $code,
        ], $status, $headers);
        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }
}
