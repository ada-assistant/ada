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

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * The path of a request as the router and `access_control` read it. Request::getPathInfo() is the
 * raw one: a guard that compares it would be walked around with an escaped letter ("/api/%77eb"),
 * which still reaches the same controller.
 */
final class RequestPath
{
    public static function of(Request $request): string
    {
        return rawurldecode($request->getPathInfo());
    }

    public static function isUnder(Request $request, string $prefix): bool
    {
        $path = self::of($request);

        return $prefix === $path || str_starts_with($path, rtrim($prefix, '/').'/');
    }
}
