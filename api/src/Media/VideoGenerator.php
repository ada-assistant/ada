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

use Symfony\Component\Clock\ClockInterface;

/**
 * Films through `POST <base_url>/v1/videos`, whose answer takes one of three shapes because no
 * provider agrees with another: the video itself, an OpenAI-style `data[]` (Pollinations through
 * "path": "/v1/images/generations", LocalAI), or a job to poll until it is done (OpenRouter,
 * Gemini, vLLM-omni, Together, xAI). The whole generation is held to a deadline.
 */
final readonly class VideoGenerator
{
    private const int DEADLINE = 300;
    private const int DEFAULT_INTERVAL = 5;
    private const int MAX_INTERVAL = 30;
    private const array DONE = ['completed', 'succeeded', 'success', 'done'];
    private const array FAILED = ['failed', 'error', 'expired', 'cancelled', 'canceled'];

    public function __construct(private MediaEndpoint $endpoint, private ClockInterface $clock)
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
     * @param array<string, mixed> $parameters per-call body fields, they win over the model's options
     *
     * @return array{bytes: string, mime: string, cost: array{input: int, output: int, raw_input: int, raw_output: int, model: string}}
     *
     * @throws \RuntimeException with a message the model can read
     */
    public function generate(string $prompt, array $parameters = []): array
    {
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', self::DEADLINE));
        $created = $this->endpoint->post(
            array_merge($this->endpoint->options(), $parameters, ['model' => $this->endpoint->model(), 'prompt' => $prompt]),
            '/v1/videos',
        );
        if ($created['status'] >= 400) {
            throw $this->endpoint->refusal($created);
        }

        if (!str_contains($created['contentType'], 'json')) {
            return $this->endpoint->accept($created['body']);
        }

        $payload = $this->endpoint->json($created);
        $job = $payload;
        $usage = $this->endpoint->usageOf($job);
        $location = $this->endpoint->url('/v1/videos');
        $interval = $created['retryAfter'];

        while (true) {
            $status = strtolower(\is_string($job['status'] ?? null) ? $job['status'] : '');
            if (\in_array($status, self::FAILED, true)) {
                throw new \RuntimeException(\sprintf('The video provider could not make the video: %s', $this->endpoint->errorText($job['error'] ?? $job['message'] ?? null)));
            }

            if ('' === $status || \in_array($status, self::DONE, true)) {
                $bytes = $this->endpoint->resultOf($job);
                if (null !== $bytes) {
                    return $this->endpoint->accept($bytes, $usage);
                }
            }

            $id = $payload['id'] ?? $payload['request_id'] ?? null;
            if (!\is_string($id) || '' === $id) {
                throw new \RuntimeException('The video provider returned no video.');
            }

            if (\in_array($status, self::DONE, true)) {
                return $this->endpoint->accept($this->content($this->pollUrl($payload, $location, $id).'/content'), $usage);
            }

            if ($this->clock->now() >= $deadline) {
                throw new \RuntimeException('The video is taking too long to generate. Do not retry; tell the user.');
            }

            $this->clock->sleep(clamp($interval ?? self::DEFAULT_INTERVAL, 1, self::MAX_INTERVAL));

            $poll = $this->endpoint->get($this->pollUrl($payload, $location, $id));
            if ($poll['status'] >= 400) {
                throw $this->endpoint->refusal($poll);
            }
            $job = $this->endpoint->json($poll);
            $usage = $this->endpoint->usageOf($job) ?? $usage;
            $interval = $poll['retryAfter'];
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function pollUrl(array $payload, string $location, string $id): string
    {
        $named = $payload['polling_url'] ?? null;

        return \is_string($named) && $this->endpoint->isOwnUrl($named) ? $named : rtrim($location, '/').'/'.rawurlencode($id);
    }

    private function content(string $url): string
    {
        $response = $this->endpoint->get($url);
        if ($response['status'] >= 400) {
            throw $this->endpoint->refusal($response);
        }

        return $this->endpoint->bytesOf($response);
    }
}
