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

namespace App\Ai\Http;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Flattens the typed content parts some providers (Mistral, with reasoning on) return in place of a
 * string: `content: [{type: thinking, thinking: [{type: text, text}]}, {type: text, text}]`. The
 * generic bridge only reads a string `content`, with the trace in `reasoning_content`, so the parts
 * are rewritten into that shape before it sees them. A response whose `content` is already a string
 * goes through byte for byte, which keeps every other provider untouched.
 *
 * The request goes the other way: a tool without arguments gets an empty `parameters` object (the
 * vendor omits it, Mistral's schema requires it), and on Mistral's own platform a replayed
 * `reasoning_content` is sent back as the same typed parts, the field being refused there.
 */
final class ChunkedContentHttpClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ('POST' !== strtoupper($method) || !str_contains($url, '/chat/completions')) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        if (\is_string($options['body'] ?? null)) {
            $options['body'] = self::rewriteRequest($options['body'], 'api.mistral.ai' === parse_url($url, \PHP_URL_HOST));
        }

        $mode = 'none';
        $buffer = '';

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$mode, &$buffer): \Generator {
            if ($chunk->isTimeout()) {
                yield $chunk;

                return;
            }

            if ($chunk->isFirst()) {
                $type = $context->getHeaders()['content-type'][0] ?? '';
                $mode = 200 !== $context->getStatusCode() ? 'none' : (str_contains($type, 'text/event-stream') ? 'sse' : (str_contains($type, 'json') ? 'json' : 'none'));
                yield $chunk;

                return;
            }

            if ('none' === $mode) {
                yield $chunk;

                return;
            }

            $buffer .= $chunk->getContent();

            if ('sse' === $mode) {
                // events are line based: a line only leaves once complete, a partial one waits for its end
                $end = strrpos($buffer, "\n");
                if (false !== $end) {
                    $complete = substr($buffer, 0, $end + 1);
                    $buffer = substr($buffer, $end + 1);
                    yield $context->createChunk(self::rewriteLines($complete));
                }
            }

            if ($chunk->isLast()) {
                if ('' !== $buffer) {
                    yield $context->createChunk('sse' === $mode ? self::rewriteLines($buffer) : self::rewriteBody($buffer));
                    $buffer = '';
                }

                yield $chunk;
            }
        });
    }

    /**
     * @param array<string, mixed> $payload a decoded completion or completion chunk
     *
     * @return array<string, mixed>
     */
    public static function flatten(array $payload): array
    {
        foreach ($payload['choices'] ?? [] as $i => $choice) {
            foreach (['delta', 'message'] as $key) {
                $content = $choice[$key]['content'] ?? null;
                if (!\is_array($content)) {
                    continue;
                }

                [$text, $thinking] = self::split($content);
                $part = $choice[$key];
                unset($part['content']);
                if ('' !== $text || 'message' === $key) {
                    $part['content'] = $text;
                }
                if ('' !== $thinking) {
                    $part['reasoning_content'] = ($part['reasoning_content'] ?? '').$thinking;
                }
                $payload['choices'][$i][$key] = $part;
            }
        }

        return $payload;
    }

    public static function rewriteRequest(string $body, bool $mistral): string
    {
        $toolsToFix = str_contains($body, '"tools"') && str_contains($body, '"function"');
        $reasoningToMove = $mistral && str_contains($body, 'reasoning_content');
        if (!$toolsToFix && !$reasoningToMove) {
            return $body;
        }

        // objects stay objects: an empty `{}` decoded as an array would come back as `[]`
        $payload = json_decode($body);
        if (!$payload instanceof \stdClass) {
            return $body;
        }

        $changed = false;
        foreach (\is_array($payload->tools ?? null) ? $payload->tools : [] as $tool) {
            if ($tool instanceof \stdClass && 'function' === ($tool->type ?? null) && ($tool->function ?? null) instanceof \stdClass && !isset($tool->function->parameters)) {
                $tool->function->parameters = (object) ['type' => 'object', 'properties' => new \stdClass()];
                $changed = true;
            }
        }

        if ($mistral) {
            foreach (\is_array($payload->messages ?? null) ? $payload->messages : [] as $message) {
                if (!$message instanceof \stdClass || 'assistant' !== ($message->role ?? null) || !\is_string($message->reasoning_content ?? null)) {
                    continue;
                }

                $parts = [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => $message->reasoning_content]]]];
                if (\is_string($message->content ?? null) && '' !== $message->content) {
                    $parts[] = ['type' => 'text', 'text' => $message->content];
                }
                $message->content = $parts;
                unset($message->reasoning_content);
                $changed = true;
            }
        }

        // same flags as the vendor's body encoder, so the bytes stay stable from one turn to the next
        return $changed ? json_encode($payload, \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR) : $body;
    }

    private static function rewriteLines(string $lines): string
    {
        return implode("\n", array_map(static function (string $line): string {
            if (!str_starts_with($line, 'data:') || !preg_match('/"content"\s*:\s*\[/', $line)) {
                return $line;
            }

            $payload = json_decode(trim(substr($line, 5)), true);

            return \is_array($payload) ? 'data: '.json_encode(self::flatten($payload), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) : $line;
        }, explode("\n", $lines)));
    }

    private static function rewriteBody(string $body): string
    {
        if (!preg_match('/"content"\s*:\s*\[/', $body)) {
            return $body;
        }

        $payload = json_decode($body, true);

        return \is_array($payload) ? json_encode(self::flatten($payload), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) : $body;
    }

    /**
     * @param array<mixed> $parts
     *
     * @return array{string, string} the answer text and the reasoning trace
     */
    private static function split(array $parts): array
    {
        $text = '';
        $thinking = '';

        foreach ($parts as $part) {
            if (\is_string($part)) {
                $text .= $part;
                continue;
            }
            if (!\is_array($part)) {
                continue;
            }

            if ('thinking' === ($part['type'] ?? null)) {
                $inner = $part['thinking'] ?? '';
                $thinking .= \is_array($inner) ? self::split($inner)[0] : (\is_string($inner) ? $inner : '');
            } elseif ('text' === ($part['type'] ?? null) && \is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        return [$text, $thinking];
    }
}
