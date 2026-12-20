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

namespace App\Tool\Web;

use App\Ai\Citation\CitationRegistry;
use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Enum\UserCapability;
use App\Http\ArticleExtractor;
use App\Http\BlockedAddressException;
use App\Http\BoundedBody;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTool('web_fetch', description: 'Fetch an HTTPS URL. Last resort when no higher-level tool covers it. HTML comes back as article text.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.web_fetch', 'lucide:link', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::EVERYWHERE, bulkRead: true, capability: UserCapability::WEB_ACCESS)])]
final class WebFetchTool implements HasSourcesInterface
{
    use HasSourcesTrait;

    // one page must not be able to eat the whole context: ~15k chars ≈ 4-5k tokens,
    // so even a run with many fetches back-to-back stays affordable
    private const int MAX_BODY_CHARS = 15_000;
    private const int MAX_BODY_BYTES = 5 * 1024 * 1024;

    // a full header dump is noise for the model (and leaks Set-Cookie into the transcript)
    private const array KEPT_HEADERS = [
        'content-type', 'content-length', 'last-modified', 'etag',
        'location', // max_redirects=0 → the model needs it to follow a 3xx itself
        'retry-after',
    ];

    public function __construct(
        #[Target('publicClient')] private HttpClientInterface $publicClient,
        private ArticleExtractor $extractor,
        private CitationRegistry $citations,
    ) {
    }

    /**
     * @param string $url     Must start with https://
     * @param string $headers JSON object string, e.g. {"Accept": "application/json"}
     * @param bool   $extract readable article text; false returns the raw source
     */
    public function __invoke(
        string $url,
        // defaulted, not required: models routinely omit it for a plain GET, and a missing
        // mandatory parameter aborts the call before the tool ever runs
        #[Schema(enum: ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])]
        string $method = 'GET',
        string $headers = '{}',
        ?string $body = null,
        #[Schema(minimum: 1, maximum: 30)]
        int $timeout = 10,
        bool $extract = true,
    ): string {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('Only HTTPS URLs are allowed. HTTP is not supported.');
        }

        /** @var array<string, string> $parsedHeaders */
        $parsedHeaders = json_decode($headers, true) ?? [];

        $options = [
            'timeout' => $timeout,
            'max_duration' => $timeout * 2,
            'max_redirects' => 0,
            'headers' => $parsedHeaders,
        ];

        if (null !== $body) {
            $decoded = json_decode($body, true);
            if (\JSON_ERROR_NONE === json_last_error() && \is_array($decoded)) {
                $options['json'] = $decoded;
            } else {
                $options['body'] = $body;
            }
        }

        try {
            $response = $this->publicClient->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
        } catch (\Throwable $e) {
            throw BlockedAddressException::from($e) ?? $e;
        }
        $contentType = $responseHeaders['content-type'][0] ?? '';

        $payload = [
            'status' => $statusCode,
            'headers' => $this->keptHeaders($responseHeaders),
        ];

        try {
            // only the beginning is ever shown: nothing past this is worth holding in memory
            [$raw] = BoundedBody::read($this->publicClient, $response, self::MAX_BODY_BYTES);
        } catch (\Throwable $e) {
            throw BlockedAddressException::from($e) ?? $e;
        }

        if (str_contains($contentType, 'json')) {
            // API path: keep the structure the model expects, unless the payload is itself huge —
            // a truncated JSON object wouldn't parse, so degrade to a flagged raw string
            $decoded = \strlen($raw) <= self::MAX_BODY_CHARS ? json_decode($raw, true) : null;
            if (\is_array($decoded)) {
                $payload['body'] = $decoded;
                $payload['truncated'] = false;
            } else {
                $payload['body'] = mb_substr($raw, 0, self::MAX_BODY_CHARS);
                $payload['truncated'] = true;
                $payload['note'] = 'JSON payload too large to return whole; the text above is the raw (invalid because cut) beginning. Re-request with narrower query parameters, a page/limit, or a field selector — do not re-issue the identical call.';
            }
        } elseif ($extract) {
            [$text, $truncated] = $this->extractor->extract($raw, $url, self::MAX_BODY_CHARS);
            $payload['body'] = $text;
            $payload['truncated'] = $truncated;
            if ($truncated) {
                $payload['note'] = 'Only the beginning of the extracted article text is shown. Do not re-fetch the same URL hoping for more — use a more specific URL if you need the rest.';
            }
        } else {
            $payload['body'] = mb_substr($raw, 0, self::MAX_BODY_CHARS);
            $payload['truncated'] = mb_strlen($raw) > self::MAX_BODY_CHARS;
            if ($payload['truncated']) {
                $payload['note'] = 'Raw response truncated to the character cap. Do not re-issue the identical call.';
            }
        }

        if ($statusCode < 400) {
            $host = parse_url($url, \PHP_URL_HOST) ?? $url;
            $this->addSource(new Source($host, $url, ''));
            $payload['ref'] = $this->citations->ref($url);
        }

        return ToolOutput::encode($payload);
    }

    /**
     * @param array<string, list<string>> $headers
     *
     * @return array<string, string>
     */
    private function keptHeaders(array $headers): array
    {
        $kept = [];
        foreach (self::KEPT_HEADERS as $name) {
            if (isset($headers[$name][0])) {
                $kept[$name] = $headers[$name][0];
            }
        }

        return $kept;
    }
}
