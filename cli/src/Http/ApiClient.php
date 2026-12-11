<?php

declare(strict_types=1);

namespace Ada\Cli\Http;

use Ada\Cli\Agent\Attachment;
use Ada\Cli\Version;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Thin wrapper over symfony/http-client for /api/cli/* — short timeout (separate from any
 * future long-lived SSE client), Bearer auth, and the two server-driven failure modes every
 * caller must handle the same way: a revoked/expired session, and a server that requires a
 * newer CLI.
 */
final class ApiClient
{
    private const int TIMEOUT_SECONDS = 10;

    // idle time on the wire, so a slow link uploading several megabytes is not cut
    private const float UPLOAD_TIMEOUT_SECONDS = 60.0;

    private readonly HttpClientInterface $client;

    public function __construct(
        private readonly string $server,
        private readonly ?string $token = null,
        ?HttpClientInterface $client = null,
        bool $insecure = false,
        ?string $sessionId = null,
    ) {
        $this->assertSecureServer($server);

        $headers = ['User-Agent' => \sprintf('ada-cli/%s (%s)', Version::TAG, \PHP_OS_FAMILY)];
        if (null !== $this->token) {
            $headers['Authorization'] = 'Bearer '.$this->token;
        }

        if (null !== $sessionId) {
            $headers['X-Ada-Session'] = $sessionId;
        }

        $options = [
            'base_uri' => rtrim($server, '/').'/',
            'headers' => $headers,
            'timeout' => self::TIMEOUT_SECONDS,
        ];
        if ($insecure) {
            $options['verify_peer'] = false;
            $options['verify_host'] = false;
        }

        $this->client = ($client ?? HttpClient::create())->withOptions($options);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload, ?float $timeoutSeconds = null): array
    {
        $options = ['json' => $payload];
        if (null !== $timeoutSeconds) {
            $options['timeout'] = $timeoutSeconds;
        }

        return $this->handle($this->client->request('POST', ltrim($path, '/'), $options));
    }

    /**
     * A message with files: a multipart form, the files streamed from disk instead of read into memory.
     *
     * @param array<string, string> $fields
     * @param list<Attachment>      $files
     *
     * @return array<string, mixed>
     */
    public function postMultipart(string $path, array $fields, array $files, float $timeoutSeconds = self::UPLOAD_TIMEOUT_SECONDS): array
    {
        $parts = $fields;
        foreach ($files as $file) {
            $parts['attachments'][] = DataPart::fromPath($file->path, $file->name, $file->mime);
        }
        $form = new FormDataPart($parts);

        return $this->handle($this->client->request('POST', ltrim($path, '/'), [
            'headers' => $form->getPreparedHeaders()->toArray(),
            'body' => $form->bodyToIterable(),
            'timeout' => $timeoutSeconds,
        ]));
    }

    /**
     * A POST the caller will ask about later (PendingCall::poll()), with room for a slow answer.
     *
     * @param array<string, mixed> $payload
     */
    public function postLater(string $path, array $payload, float $timeoutSeconds): PendingCall
    {
        $response = $this->client->request('POST', ltrim($path, '/'), ['json' => $payload, 'timeout' => $timeoutSeconds]);

        return new PendingCall($this->client, $response, fn (ResponseInterface $response): array => $this->handle($response));
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $path): array
    {
        return $this->handle($this->client->request('GET', ltrim($path, '/')));
    }

    public function delete(string $path): void
    {
        $this->handle($this->client->request('DELETE', ltrim($path, '/')), expectBody: false);
    }

    public function getServer(): string
    {
        return $this->server;
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(ResponseInterface $response, bool $expectBody = true): array
    {
        $status = $response->getStatusCode();
        $minVersion = $response->getHeaders(false)['x-ada-cli-min-version'][0] ?? null;

        if (Version::isOlderThan($minVersion)) {
            throw new UpgradeRequiredException(\sprintf('This server requires ada-cli %s or newer (running %s). Run `ada --update` to upgrade.', $minVersion, Version::TAG));
        }

        if (401 === $status) {
            throw new SessionRevokedException('Session revoked or expired. Run `ada` and type /login again.');
        }

        if (426 === $status) {
            throw new UpgradeRequiredException('This server requires a newer version of the Ada CLI. Run `ada --update` to upgrade.');
        }

        if ($status >= 400 && str_starts_with($response->getHeaders(false)['content-type'][0] ?? '', 'application/problem+json')) {
            $problem = json_decode($response->getContent(false), true);
            $problem = \is_array($problem) ? $problem : [];

            throw new ApiProblemException($status, \is_string($problem['code'] ?? null) ? $problem['code'] : 'error', self::problemDetail($problem));
        }

        // a 5xx, or a 4xx carrying no body, is a genuine transport/server failure. A 4xx with a plain
        // JSON body (not problem+json) is protocol data the caller must inspect itself — RFC 8628's
        // device/token poll deliberately answers authorization_pending/slow_down/access_denied/
        // expired_token as HTTP 400, and that is not an exceptional condition.
        if ($status >= 500) {
            throw new \RuntimeException(\sprintf('Ada server returned HTTP %d: %s', $status, $response->getContent(false)));
        }

        if (!$expectBody) {
            if ($status >= 400) {
                throw new \RuntimeException(\sprintf('Ada server returned HTTP %d: %s', $status, $response->getContent(false)));
            }

            return [];
        }

        $content = $response->getContent(false);
        if ('' === $content) {
            return [];
        }

        $decoded = json_decode($content, true);
        if (!\is_array($decoded)) {
            if ($status >= 400) {
                throw new \RuntimeException(\sprintf('Ada server returned HTTP %d: %s', $status, $content));
            }

            return [];
        }

        return $decoded;
    }

    /**
     * A 422 names what is wrong in `violations[].title` (which file, which limit); `detail` alone may be generic.
     *
     * @param array<mixed> $problem
     */
    private static function problemDetail(array $problem): string
    {
        $titles = [];
        foreach (\is_array($problem['violations'] ?? null) ? $problem['violations'] : [] as $violation) {
            if (\is_array($violation) && \is_string($violation['title'] ?? null) && '' !== $violation['title']) {
                $titles[] = $violation['title'];
            }
        }

        if ([] !== $titles) {
            return implode(' ', \array_slice($titles, 0, 3));
        }

        return \is_string($problem['detail'] ?? null) ? $problem['detail'] : '';
    }

    private function assertSecureServer(string $server): void
    {
        $host = parse_url($server, \PHP_URL_HOST);
        $scheme = parse_url($server, \PHP_URL_SCHEME);
        $isLocal = \in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ('https' !== $scheme && !$isLocal) {
            throw new \InvalidArgumentException(\sprintf('Refusing to talk to "%s" over a non-HTTPS connection. Use an https:// address (localhost is exempt).', $server));
        }
    }
}
