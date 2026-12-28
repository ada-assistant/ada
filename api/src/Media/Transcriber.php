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

use App\Enum\MediaKind;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Turns a recording into text through `POST <base_url>/v1/audio/transcriptions`: OpenAI's speech-to-text,
 * which faster-whisper, LocalAI, vLLM, Groq and Mistral also serve. The recording is read from where PHP
 * received it and is never kept.
 */
final readonly class Transcriber
{
    // what a browser records and what the endpoint reads; a sound-only WebM or MP4 is still sniffed as a video
    private const array EXTENSIONS = [
        'audio/webm' => 'webm',
        'video/webm' => 'webm',
        'audio/mp4' => 'm4a',
        'video/mp4' => 'mp4',
        'audio/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
    ];
    private const int TIMEOUT = 60;

    public function __construct(private MediaEndpoint $endpoint)
    {
    }

    public function isConfigured(): bool
    {
        return $this->endpoint->isConfigured();
    }

    /**
     * @return string|null the extension the provider reads the format from, null for anything but a recording
     */
    public function extensionOf(string $path): ?string
    {
        $detected = (new \finfo(\FILEINFO_MIME_TYPE))->file($path);

        return \is_string($detected) ? self::EXTENSIONS[MediaKind::canonicalMime($detected)] ?? null : null;
    }

    /**
     * @param string|null $language the speaker's language as a hint (ISO 639-1), which spares the model a guess on a short recording
     *
     * @return array{text: string, cost: array{input: int, output: int, raw_input: int, raw_output: int, model: string}}
     *
     * @throws \RuntimeException when the provider refused or returned no text
     */
    public function transcribe(string $path, string $extension, ?string $language = null): array
    {
        $fields = ['response_format' => 'json'];
        foreach ($this->endpoint->options() as $name => $value) {
            if (\is_scalar($value)) {
                $fields[$name] = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }
        if (null !== $language && 1 === preg_match('/^[a-z]{2}/', $language, $code)) {
            $fields['language'] ??= $code[0];
        }
        $fields['model'] = $this->endpoint->model();
        $fields['file'] = DataPart::fromPath($path, 'audio.'.$extension);

        $response = $this->endpoint->upload($fields, '/v1/audio/transcriptions', self::TIMEOUT);
        if ($response['status'] >= 400) {
            throw $this->endpoint->refusal($response);
        }

        $payload = $this->endpoint->json($response);
        if (!\is_string($payload['text'] ?? null)) {
            throw new \RuntimeException('The transcription provider returned no text.');
        }

        return ['text' => trim($payload['text']), 'cost' => $this->endpoint->cost($this->endpoint->usageOf($payload))];
    }
}
