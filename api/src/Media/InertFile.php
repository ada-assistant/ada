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

namespace App\Media;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers of a file served from our own origin, whoever made it: cacheable by its owner only, never
 * sniffed into something else, and inert if opened on its own.
 */
final class InertFile
{
    private const int CACHE_SECONDS = 31_536_000;

    public static function harden(BinaryFileResponse $response): BinaryFileResponse
    {
        // a file never changes once stored; private since it sits behind the session
        $response->setPrivate();
        $response->setMaxAge(self::CACHE_SECONDS);
        $response->headers->addCacheControlDirective('immutable');
        self::neutralize($response);

        return $response;
    }

    /**
     * For a document built on request (the memory export): the same inertness, without the year of cache.
     */
    public static function neutralize(Response $response): Response
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }
}
