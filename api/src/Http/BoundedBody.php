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

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads a response somebody else controls without holding more than `$maxBytes` of it: the count
 * is taken on the decoded chunks, so a small compressed body that inflates to gigabytes stops
 * there too, and the transfer is cancelled.
 */
final class BoundedBody
{
    /**
     * @param HttpClientInterface $client the client that made `$response`
     *
     * @return array{string, bool} the body, cut at `$maxBytes`, and whether it was cut
     */
    public static function read(HttpClientInterface $client, ResponseInterface $response, int $maxBytes): array
    {
        $body = '';
        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (\strlen($body) > $maxBytes) {
                $response->cancel();

                return [substr($body, 0, $maxBytes), true];
            }
        }

        return [$body, false];
    }
}
