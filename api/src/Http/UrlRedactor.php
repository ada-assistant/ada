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

/**
 * What a log line may say about a user-supplied URL: the URL itself is a secret (a calendar feed
 * is a capability link, a push endpoint addresses one browser), so only its host and a short
 * fingerprint leave the process.
 */
final class UrlRedactor
{
    public static function host(string $url): string
    {
        $host = parse_url($url, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? $host : 'unknown';
    }

    public static function fingerprint(string $url): string
    {
        return substr(hash('sha256', $url), 0, 12);
    }

    /**
     * Strips the URL from a message that may quote it (HTTP client errors do), so the text can be
     * logged without handing the secret to the log sink.
     */
    public static function scrub(string $message, string $url): string
    {
        return '' === $url ? $message : str_replace($url, '<'.self::host($url).'>', $message);
    }
}
