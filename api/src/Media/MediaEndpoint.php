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
use App\Http\GuardedFetcher;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The provider behind one kind of generated media: a "models" entry whose "modalities.output" is "image",
 * "audio" or "video", in the configuration, or the one that transcribes a recording. Built by
 * MediaEndpointFactory; unconfigured, isConfigured() is false and the tool is gated out.
 *
 * The plain HTTP client is used on purpose, not the retrying "app.ai.http_client": a retry after a
 * timeout would be a second paid generation. Every error is worded for the model to read.
 */
final readonly class MediaEndpoint
{
    private const int MAX_ERROR_LENGTH = 300;
    private const int POLL_TIMEOUT = 30;

    /**
     * @param array<string, mixed> $options         sent verbatim in the request body, under the call's own arguments
     * @param string|null          $path            replaces the generator's default path for a provider that serves it elsewhere
     * @param int                  $quotaCost       output tokens billed to the quota for a generation whose provider reports no usage
     * @param float                $quotaMultiplier weights the usage a provider does report
     */
    public function __construct(
        private HttpClientInterface $httpClient,
        private GuardedFetcher $fetcher,
        private MediaKind $kind,
        private ?string $baseUrl = null,
        private ?string $apiKey = null,
        private ?string $model = null,
        private array $options = [],
        private ?string $path = null,
        private int $quotaCost = 0,
        private float $quotaMultiplier = 1.0,
        private string $name = '',
    ) {
    }

    public function kind(): MediaKind
    {
        return $this->kind;
    }

    public function isConfigured(): bool
    {
        return null !== $this->model && '' !== $this->model && '' !== trim((string) $this->baseUrl);
    }

    public function model(): string
    {
        return (string) $this->model;
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    // a base_url written with its "/v1" suffix must not become ".../v1/v1/..."; an explicit path is
    // taken as the provider wrote it, so the base_url is left alone
    public function url(string $defaultPath): string
    {
        if (null !== $this->path && '' !== $this->path) {
            return rtrim((string) $this->baseUrl, '/').$this->path;
        }

        $root = (string) preg_replace('#/v1/?$#', '', rtrim((string) $this->baseUrl, '/'));

        return $root.$defaultPath;
    }

    // the provider may name where to poll: only on its own host, the key is sent there
    public function isOwnUrl(string $url): bool
    {
        $own = parse_url((string) $this->baseUrl);
        $other = parse_url($url);
        if (!\is_array($own) || !\is_array($other) || !isset($own['host'], $other['host'])) {
            return false;
        }

        return strtolower($own['host']) === strtolower($other['host'])
            && ($own['port'] ?? null) === ($other['port'] ?? null)
            && ($own['scheme'] ?? null) === ($other['scheme'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status: int, contentType: string, body: string, retryAfter: int|null}
     */
    public function post(array $body, string $defaultPath): array
    {
        return $this->send('POST', $this->url($defaultPath), [
            'json' => $body,
            'timeout' => $this->kind->timeout(),
            'max_duration' => $this->kind->maxDuration(),
        ]);
    }

    /**
     * A file sent as multipart/form-data (a recording to transcribe): one paid call like any other, never retried.
     *
     * @param array<string, string|DataPart> $fields
     *
     * @return array{status: int, contentType: string, body: string, retryAfter: int|null}
     */
    public function upload(array $fields, string $defaultPath, int $timeout): array
    {
        $form = new FormDataPart($fields);

        return $this->send('POST', $this->url($defaultPath), [
            'headers' => $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
            'timeout' => $timeout,
            'max_duration' => $timeout,
        ]);
    }

    /**
     * @return array{status: int, contentType: string, body: string, retryAfter: int|null}
     */
    public function get(string $url): array
    {
        return $this->send('GET', $url, ['timeout' => self::POLL_TIMEOUT, 'max_duration' => $this->kind->maxDuration()]);
    }

    /**
     * A file the provider hosts elsewhere, fetched without the key.
     */
    public function download(string $url): string
    {
        try {
            $download = $this->fetcher->get($url, [], $this->kind->maxDuration(), $this->kind->maxBytes());
        } catch (\Throwable) {
            throw new \RuntimeException(\sprintf('The generated %s could not be downloaded from the provider.', $this->kind->value));
        }

        if (200 !== $download['status'] || '' === $download['body']) {
            throw new \RuntimeException(\sprintf('The generated %s could not be downloaded from the provider (HTTP %d).', $this->kind->value, $download['status']));
        }

        return $download['body'];
    }

    public function decodeBase64(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        if (false === $bytes || '' === $bytes) {
            throw new \RuntimeException(\sprintf('The %s provider returned an unreadable %s.', $this->kind->value, $this->kind->value));
        }

        return $bytes;
    }

    /**
     * @param array{status: int, contentType: string, body: string, retryAfter: int|null} $response
     *
     * @return array<array-key, mixed>
     */
    public function json(array $response): array
    {
        $payload = json_decode($response['body'], true);
        if (!\is_array($payload)) {
            throw new \RuntimeException(\sprintf('The %s provider returned no %s.', $this->kind->value, $this->kind->value));
        }

        return $payload;
    }

    /**
     * The file a finished call carries (the body itself, or what its JSON points to) and the usage
     * that JSON reports, decoded in one pass: an image can be megabytes of base64.
     *
     * @param array{status: int, contentType: string, body: string, retryAfter: int|null} $response
     *
     * @return array{bytes: string, usage: array{input: int, output: int}|null}
     */
    public function receive(array $response): array
    {
        if (!str_contains($response['contentType'], 'json')) {
            return ['bytes' => $response['body'], 'usage' => null];
        }

        $payload = $this->json($response);
        $bytes = $this->resultOf($payload)
            ?? throw new \RuntimeException(\sprintf('The %s provider returned no %s.', $this->kind->value, $this->kind->value));

        return ['bytes' => $bytes, 'usage' => $this->usageOf($payload)];
    }

    /**
     * @param array{status: int, contentType: string, body: string, retryAfter: int|null} $response
     */
    public function bytesOf(array $response): string
    {
        return $this->receive($response)['bytes'];
    }

    /**
     * What the provider says the call consumed, in tokens: OpenAI's gpt-image reports it, most
     * others do not. A zero is "not reported" (gateways fill it in blindly), so the fixed cost applies.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array{input: int, output: int}|null
     */
    public function usageOf(array $payload): ?array
    {
        $usage = $payload['usage'] ?? null;
        if (!\is_array($usage)) {
            return null;
        }

        $input = $this->tokens($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
        $output = $this->tokens($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);
        if (0 === $input + $output) {
            $output = $this->tokens($usage['total_tokens'] ?? null);
        }

        return 0 === $input + $output ? null : ['input' => $input, 'output' => $output];
    }

    /**
     * What one generation bills the quota: the reported usage weighted by "quota_multiplier", else "quota_cost".
     *
     * @param array{input: int, output: int}|null $usage
     *
     * @return array{input: int, output: int, raw_input: int, raw_output: int, model: string}
     */
    public function cost(?array $usage): array
    {
        return [
            'input' => null === $usage ? 0 : (int) round($usage['input'] * $this->quotaMultiplier),
            'output' => null === $usage ? $this->quotaCost : (int) round($usage['output'] * $this->quotaMultiplier),
            'raw_input' => $usage['input'] ?? 0,
            'raw_output' => $usage['output'] ?? 0,
            'model' => $this->name,
        ];
    }

    /**
     * Providers disagree on where a result sits: OpenAI-style data[0], a bare url, Mistral's
     * audio_data, a video job's outputs. Null while the payload carries none.
     *
     * @param array<array-key, mixed> $payload
     */
    public function resultOf(array $payload): ?string
    {
        $item = \is_array($payload['data'] ?? null) && \is_array($payload['data'][0] ?? null) ? $payload['data'][0] : [];

        foreach ([$item['b64_json'] ?? null, $payload['b64_json'] ?? null, $payload['audio_data'] ?? null] as $encoded) {
            if (\is_string($encoded) && '' !== $encoded) {
                return $this->decodeBase64($encoded);
            }
        }

        $outputs = \is_array($payload['outputs'] ?? null) ? $payload['outputs'] : [];
        $video = \is_array($payload['video'] ?? null) ? $payload['video'] : [];
        foreach ([$item['url'] ?? null, $payload['url'] ?? null, $payload['video_url'] ?? null, $outputs['video_url'] ?? null, $video['url'] ?? null] as $url) {
            if (\is_string($url) && '' !== $url) {
                return $this->download($url);
            }
        }

        return null;
    }

    private function tokens(mixed $value): int
    {
        return (\is_int($value) || \is_float($value)) && $value > 0 ? (int) $value : 0;
    }

    /**
     * @param array{status: int, contentType: string, body: string, retryAfter: int|null} $response
     */
    public function refusal(array $response): \RuntimeException
    {
        $payload = json_decode($response['body'], true);
        $error = \is_array($payload) ? ($payload['error'] ?? $payload['message'] ?? null) : null;

        return new \RuntimeException(\sprintf('The %s provider refused the request (HTTP %d): %s', $this->kind->value, $response['status'], $this->errorText($error)));
    }

    public function errorText(mixed $error): string
    {
        if (\is_array($error)) {
            $error = $error['message'] ?? null;
        }

        return mb_substr(\is_string($error) && '' !== $error ? $error : 'no detail', 0, self::MAX_ERROR_LENGTH);
    }

    /**
     * Sniffed from the bytes: a provider's Content-Type is not what we serve back to a browser.
     *
     * @param array{input: int, output: int}|null $usage what the provider reported for this call
     *
     * @return array{bytes: string, mime: string, cost: array{input: int, output: int, raw_input: int, raw_output: int, model: string}}
     */
    public function accept(string $bytes, ?array $usage = null): array
    {
        if (\strlen($bytes) > $this->kind->maxBytes()) {
            throw new \RuntimeException(\sprintf('The generated %s is too large to keep.', $this->kind->value));
        }

        $detected = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($bytes);
        $mime = \is_string($detected) ? MediaKind::canonicalMime($detected) : '';
        if (!isset($this->kind->extensions()[$mime])) {
            throw new \RuntimeException(\sprintf('The %s provider returned a file that is not a supported %s (%s).', $this->kind->value, $this->kind->value, implode(', ', array_values($this->kind->extensions()))));
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'cost' => $this->cost($usage)];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{status: int, contentType: string, body: string, retryAfter: int|null}
     */
    private function send(string $method, string $url, array $options): array
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException(\sprintf('No %s model is configured.', $this->kind->value));
        }

        $headers = ['Accept' => '*/*'];
        if ('' !== (string) $this->apiKey) {
            $headers['Authorization'] = 'Bearer '.$this->apiKey;
        }

        try {
            $response = $this->httpClient->request($method, $url, ['headers' => [...$options['headers'] ?? [], ...$headers]] + $options);
            $status = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $body = $response->getContent(false);
        } catch (ExceptionInterface) {
            throw new \RuntimeException(\sprintf('The %s provider did not answer in time or could not be reached. Do not retry; tell the user.', $this->kind->value));
        }

        $retryAfter = $responseHeaders['retry-after'][0] ?? null;

        return [
            'status' => $status,
            'contentType' => strtolower(trim(explode(';', $responseHeaders['content-type'][0] ?? '')[0])),
            'body' => $body,
            'retryAfter' => \is_string($retryAfter) && ctype_digit($retryAfter) ? (int) $retryAfter : null,
        ];
    }
}
