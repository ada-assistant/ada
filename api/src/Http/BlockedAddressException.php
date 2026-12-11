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

use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * An outbound request refused because it targets a private or reserved address.
 */
final class BlockedAddressException extends \RuntimeException
{
    /**
     * NoPrivateNetworkHttpClient reports a refusal as a plain TransportException worded
     * `Host "x" is blocked for "<url>"`; BlockedAddressExceptionTest pins that wording. The
     * returned exception carries neither the message nor the cause, which quote the URL.
     */
    public static function from(\Throwable $e): ?self
    {
        if (!$e instanceof TransportException || !str_contains($e->getMessage(), '" is blocked for "')) {
            return null;
        }

        return new self('Requests to private or reserved addresses are not allowed.');
    }
}
