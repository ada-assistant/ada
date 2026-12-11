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

namespace App\Tests\Media;

use App\Enum\MediaKind;
use App\Http\GuardedFetcher;
use App\Media\MediaEndpoint;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

trait MediaTestHelpers
{
    private const string PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAfbLI3wAAAABJRU5ErkJggg==';

    /**
     * @param array<string, mixed> $options
     */
    private function endpoint(MediaKind $kind, MockHttpClient $client, array $options = [], ?string $apiKey = 'secret', ?MockHttpClient $downloads = null, string $baseUrl = 'https://media.example/', ?string $path = null, int $quotaCost = 0, float $quotaMultiplier = 1.0): MediaEndpoint
    {
        return new MediaEndpoint($client, new GuardedFetcher($downloads ?? $client), $kind, $baseUrl, $apiKey, 'the-model', $options, $path, $quotaCost, $quotaMultiplier);
    }

    private function inertEndpoint(MediaKind $kind): MediaEndpoint
    {
        $client = new MockHttpClient();

        return new MediaEndpoint($client, new GuardedFetcher($client), $kind);
    }

    private function json(mixed $payload, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($payload, \JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
    }

    private function binary(string $bytes, string $contentType): MockResponse
    {
        return new MockResponse($bytes, ['response_headers' => ['content-type: '.$contentType]]);
    }

    private static function png(): string
    {
        return (string) base64_decode(self::PNG_BASE64);
    }

    // 8 samples of silence: the smallest thing finfo calls a wav
    private static function wav(): string
    {
        return 'RIFF'.pack('V', 44).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', 8).str_repeat("\0", 8);
    }

    private static function mp3(): string
    {
        return "ID3\x03\0\0\0\0\0\0\xff\xfb\x90\x00".str_repeat("\0", 413);
    }

    private static function mp4(): string
    {
        return "\0\0\0\x18ftypmp42\0\0\0\0mp42isom\0\0\0\x08free";
    }
}
