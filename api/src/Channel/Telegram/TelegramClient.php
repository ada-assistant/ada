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

namespace App\Channel\Telegram;

use App\Channel\AttachmentDownload;
use App\Channel\ChannelRateLimited;
use App\Channel\ChannelSettingsProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Telegram Bot API. The token is part of every URL (`/bot<token>/<method>`), so nothing here
 * may put a URL where it could be read: the client is one that logs no request, and an error
 * never carries the transport's own message.
 */
class TelegramClient
{
    public const string NAME = 'telegram';
    private const string HOST = 'https://api.telegram.org';

    public function __construct(
        #[Autowire(service: 'app.http_client.unlogged')]
        private readonly HttpClientInterface $httpClient,
        private readonly ChannelSettingsProvider $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return mixed the `result` of Telegram's answer
     *
     * @throws ChannelRateLimited
     * @throws TelegramApiException
     * @throws \RuntimeException    when Telegram could not be reached
     */
    public function call(string $method, array $parameters = [], int $timeoutSeconds = 15): mixed
    {
        $token = ($this->settings->for(self::NAME) ?? throw new \RuntimeException('Telegram is not set up under "channels" in the configuration.'))->required('bot_token');

        try {
            $answer = $this->httpClient->request('POST', self::HOST.'/bot'.$token.'/'.$method, [
                'json' => [] === $parameters ? new \stdClass() : $parameters,
                'timeout' => $timeoutSeconds,
                'max_duration' => $timeoutSeconds + 5,
            ])->toArray(false);
        } catch (HttpExceptionInterface $e) {
            // no previous exception: its message and its trace hold the URL
            throw new \RuntimeException(\sprintf('Telegram could not be reached for %s (%s).', $method, $e::class));
        }

        if (true === ($answer['ok'] ?? false)) {
            return $answer['result'] ?? null;
        }

        $code = (int) ($answer['error_code'] ?? 0);
        if (429 === $code) {
            throw new ChannelRateLimited(max(1, min(300, (int) ($answer['parameters']['retry_after'] ?? 1))));
        }

        throw new TelegramApiException($method, $code, str_replace($token, '<token>', (string) ($answer['description'] ?? 'no description')));
    }

    /**
     * A file someone sent to the bot: `getFile` gives its path, valid an hour, under an address
     * that holds the token like every other.
     *
     * @return string the path of a temporary file
     *
     * @throws ChannelRateLimited
     * @throws \RuntimeException
     */
    public function downloadFile(string $fileId, int $maxBytes): string
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $path = \is_array($file) ? ($file['file_path'] ?? null) : null;
        if (!\is_string($path) || 1 !== preg_match('#^[\w\-./]+$#', $path) || str_contains($path, '..')) {
            throw new \RuntimeException('Telegram gave no path for a file.');
        }
        $token = ($this->settings->for(self::NAME) ?? throw new \RuntimeException('Telegram is not set up under "channels" in the configuration.'))->required('bot_token');

        return AttachmentDownload::toTemporaryFile($this->httpClient, $this->httpClient->request('GET', self::HOST.'/file/bot'.$token.'/'.$path, ['timeout' => 30, 'max_redirects' => 0]), $maxBytes);
    }
}
