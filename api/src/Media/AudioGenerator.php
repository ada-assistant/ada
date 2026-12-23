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

/**
 * Speaks or composes through `POST <base_url>/v1/audio/speech`: OpenAI's text-to-speech, which
 * Pollinations, Groq, Together, OpenRouter, LocalAI and Kokoro all serve, and which Pollinations
 * also uses for music (the model decides). The answer is the audio itself, or a JSON carrying it
 * (Mistral's "audio_data").
 */
final readonly class AudioGenerator
{
    public function __construct(private MediaEndpoint $endpoint)
    {
    }

    public function isConfigured(): bool
    {
        return $this->endpoint->isConfigured();
    }

    public function model(): string
    {
        return $this->endpoint->model();
    }

    /**
     * @return array{bytes: string, mime: string, cost: array{input: int, output: int, raw_input: int, raw_output: int, model: string}}
     *
     * @throws \RuntimeException with a message the model can read
     */
    public function generate(string $text): array
    {
        // the default format differs from one provider to the next (mp3, wav, even raw pcm)
        $body = array_merge(['response_format' => 'mp3'], $this->endpoint->options(), ['model' => $this->endpoint->model(), 'input' => $text]);

        $response = $this->endpoint->post($body, '/v1/audio/speech');
        if ($response['status'] >= 400) {
            throw $this->endpoint->refusal($response);
        }

        ['bytes' => $bytes, 'usage' => $usage] = $this->endpoint->receive($response);

        return $this->endpoint->accept($bytes, $usage);
    }
}
