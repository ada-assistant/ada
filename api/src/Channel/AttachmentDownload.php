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

namespace App\Channel;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Writes a file a platform serves into a temporary one, and stops at the size Ada accepts instead
 * of trusting the size the platform announced. An error never quotes the address: on some
 * platforms it holds the bot's token.
 */
final readonly class AttachmentDownload
{
    /**
     * @throws ChannelRateLimited
     * @throws \RuntimeException
     */
    public static function toTemporaryFile(HttpClientInterface $client, ResponseInterface $response, int $maxBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ada-channel-');
        $handle = false === $path ? false : fopen($path, 'w');
        if (false === $path || false === $handle) {
            throw new \RuntimeException('No temporary file could be opened for an attachment.');
        }

        try {
            $status = $response->getStatusCode();
            if (429 === $status) {
                throw new ChannelRateLimited(max(1, min(300, (int) ($response->getHeaders(false)['retry-after'][0] ?? 1))));
            }
            // a platform that wants a sign-in answers with a page, which is not the file
            if (200 !== $status || str_starts_with($response->getHeaders(false)['content-type'][0] ?? '', 'text/html')) {
                throw new \RuntimeException(\sprintf('The platform did not serve an attachment (%d).', $status));
            }

            $written = 0;
            foreach ($client->stream($response) as $chunk) {
                $written += fwrite($handle, $chunk->getContent());
                if ($written > $maxBytes) {
                    $response->cancel();

                    throw new \RuntimeException('An attachment is larger than what a message may carry.');
                }
            }
        } catch (ExceptionInterface $e) {
            fclose($handle);
            @unlink($path);

            throw new \RuntimeException(\sprintf('An attachment could not be downloaded (%s).', $e::class));
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($path);

            throw $e;
        }
        fclose($handle);

        return $path;
    }
}
