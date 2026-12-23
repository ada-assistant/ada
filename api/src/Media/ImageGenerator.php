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
 * Draws an image through an OpenAI-compatible `POST <base_url>/v1/images/generations` — the
 * endpoint OpenAI, Pollinations and most gateways share.
 */
final readonly class ImageGenerator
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
     * @param array<string, mixed> $parameters per-call body fields (size, …), they win over the model's options
     *
     * @return array{bytes: string, mime: string, cost: array{input: int, output: int, raw_input: int, raw_output: int, model: string}}
     *
     * @throws \RuntimeException with a message the model can read
     */
    public function generate(string $prompt, array $parameters = []): array
    {
        $response = $this->endpoint->post(
            array_merge($this->endpoint->options(), $parameters, ['model' => $this->endpoint->model(), 'prompt' => $prompt, 'n' => 1]),
            '/v1/images/generations',
        );
        if ($response['status'] >= 400) {
            throw $this->endpoint->refusal($response);
        }

        ['bytes' => $bytes, 'usage' => $usage] = $this->endpoint->receive($response);

        return $this->endpoint->accept($bytes, $usage);
    }
}
