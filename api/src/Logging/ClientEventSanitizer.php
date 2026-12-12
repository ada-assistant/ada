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

namespace App\Logging;

/**
 * What the API accepts of an event built in a browser: the page is not trusted, so an envelope is
 * read item by item, only `event` items survive, and an event keeps an allowlist of keys, bounded.
 * No user, no cookie, no query string, no header but the user agent.
 */
final class ClientEventSanitizer
{
    public const MAX_BODY_BYTES = 65536;
    private const LEVELS = ['fatal', 'error', 'warning', 'info', 'debug'];
    private const MAX_TEXT = 300;
    private const MAX_FRAMES = 50;
    private const MAX_EXCEPTIONS = 5;
    private const MAX_BREADCRUMBS = 20;
    private const MAX_TAGS = 20;

    /**
     * The `event` items of an envelope (`header\n item-header\n payload\n …`), at most a few.
     *
     * @return list<array<string, mixed>>
     */
    public function events(string $body): array
    {
        if ('' === $body || \strlen($body) > self::MAX_BODY_BYTES) {
            return [];
        }

        $events = [];
        $offset = $this->skipLine($body, 0);
        while ($offset < \strlen($body) && \count($events) < 3) {
            $headerEnd = strpos($body, "\n", $offset);
            if (false === $headerEnd) {
                break;
            }
            $header = json_decode(substr($body, $offset, $headerEnd - $offset), true);
            $start = $headerEnd + 1;
            if (!\is_array($header)) {
                break;
            }

            $length = $header['length'] ?? null;
            if (\is_int($length) && $length >= 0) {
                $end = $start + $length;
            } else {
                $end = strpos($body, "\n", $start);
                $end = false === $end ? \strlen($body) : $end;
            }
            if ($end > \strlen($body)) {
                break;
            }

            if ('event' === ($header['type'] ?? null)) {
                $event = json_decode(substr($body, $start, $end - $start), true);
                if (\is_array($event)) {
                    $events[] = $event;
                }
            }
            $offset = $end + 1;
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    public function clean(array $event, string $environment, ?int $ownerId, ?string $userAgent): array
    {
        $eventId = \is_string($event['event_id'] ?? null) && 1 === preg_match('/^[0-9a-f]{32}$/', $event['event_id']) ? $event['event_id'] : bin2hex(random_bytes(16));
        $level = \in_array($event['level'] ?? null, self::LEVELS, true) ? $event['level'] : 'error';
        $timestamp = \is_int($event['timestamp'] ?? null) || \is_float($event['timestamp'] ?? null) ? $event['timestamp'] : microtime(true);

        $clean = [
            'event_id' => $eventId,
            'platform' => 'javascript',
            'level' => $level,
            'timestamp' => $timestamp,
            'environment' => $environment,
        ];

        $release = $event['release'] ?? null;
        if (\is_string($release) && 1 === preg_match('/^[\w.+-]{1,64}$/', $release)) {
            $clean['release'] = $release;
        }

        $message = $event['message'] ?? null;
        $message = \is_array($message) ? ($message['formatted'] ?? $message['message'] ?? null) : $message;
        if (\is_string($message)) {
            $clean['message'] = self::text($message);
        }

        $exceptions = $this->exceptions($event['exception'] ?? null);
        if ([] !== $exceptions) {
            $clean['exception'] = ['values' => $exceptions];
        }

        $tags = $this->tags($event['tags'] ?? null);
        if (null !== $ownerId) {
            $tags['owner_id'] = (string) $ownerId;
        }
        if ([] !== $tags) {
            $clean['tags'] = $tags;
        }

        $breadcrumbs = $this->breadcrumbs($event['breadcrumbs'] ?? null);
        if ([] !== $breadcrumbs) {
            $clean['breadcrumbs'] = $breadcrumbs;
        }

        $images = $this->images($event['debug_meta'] ?? null);
        if ([] !== $images) {
            $clean['debug_meta'] = ['images' => $images];
        }

        $contexts = $this->contexts($event['contexts'] ?? null);
        if ([] !== $contexts) {
            $clean['contexts'] = $contexts;
        }

        $request = [];
        $path = \is_array($event['request'] ?? null) ? self::path($event['request']['url'] ?? null) : null;
        if (null !== $path) {
            $request['url'] = $path;
        }
        if (null !== $userAgent && '' !== $userAgent) {
            $request['headers'] = ['User-Agent' => mb_substr($userAgent, 0, 200)];
        }
        if ([] !== $request) {
            $clean['request'] = $request;
        }

        $sdk = $event['sdk'] ?? null;
        if (\is_array($sdk) && \is_string($sdk['name'] ?? null) && \is_string($sdk['version'] ?? null)) {
            $clean['sdk'] = ['name' => mb_substr($sdk['name'], 0, 64), 'version' => mb_substr($sdk['version'], 0, 32)];
        }

        return $clean;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exceptions(mixed $exception): array
    {
        $values = \is_array($exception) ? ($exception['values'] ?? null) : null;
        if (!\is_array($values)) {
            return [];
        }

        $out = [];
        foreach (\array_slice(array_values($values), 0, self::MAX_EXCEPTIONS) as $value) {
            if (!\is_array($value) || !\is_string($value['type'] ?? null)) {
                continue;
            }
            $item = ['type' => mb_substr($value['type'], 0, 100)];
            if (\is_string($value['value'] ?? null)) {
                $item['value'] = self::text($value['value']);
            }
            $mechanism = $value['mechanism'] ?? null;
            if (\is_array($mechanism) && \is_string($mechanism['type'] ?? null)) {
                $item['mechanism'] = ['type' => mb_substr($mechanism['type'], 0, 50), 'handled' => true === ($mechanism['handled'] ?? false)];
            }
            $frames = $this->frames($value['stacktrace'] ?? null);
            if ([] !== $frames) {
                $item['stacktrace'] = ['frames' => $frames];
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function frames(mixed $stacktrace): array
    {
        $frames = \is_array($stacktrace) ? ($stacktrace['frames'] ?? null) : null;
        if (!\is_array($frames)) {
            return [];
        }

        $out = [];
        // frames run from the oldest call to the newest: the end of the stack is the one worth keeping
        foreach (\array_slice(array_values($frames), -self::MAX_FRAMES) as $frame) {
            if (!\is_array($frame)) {
                continue;
            }
            $item = [];
            foreach (['filename', 'abs_path'] as $key) {
                if (\is_string($frame[$key] ?? null)) {
                    $item[$key] = mb_substr(self::stripQuery($frame[$key]), 0, 300);
                }
            }
            foreach (['function', 'module'] as $key) {
                if (\is_string($frame[$key] ?? null)) {
                    $item[$key] = mb_substr($frame[$key], 0, 200);
                }
            }
            foreach (['lineno', 'colno'] as $key) {
                if (\is_int($frame[$key] ?? null) && $frame[$key] >= 0) {
                    $item[$key] = $frame[$key];
                }
            }
            if (\is_bool($frame['in_app'] ?? null)) {
                $item['in_app'] = $frame['in_app'];
            }
            if ([] !== $item) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function tags(mixed $tags): array
    {
        if (!\is_array($tags)) {
            return [];
        }

        $out = [];
        foreach ($tags as $name => $value) {
            if (\count($out) >= self::MAX_TAGS) {
                break;
            }
            if (\is_string($name) && 1 === preg_match('/^[\w.:-]{1,32}$/', $name) && (\is_string($value) || \is_int($value) || \is_bool($value))) {
                $out[$name] = mb_substr(\is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 0, 200);
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function breadcrumbs(mixed $breadcrumbs): array
    {
        $values = \is_array($breadcrumbs) ? ($breadcrumbs['values'] ?? $breadcrumbs) : null;
        if (!\is_array($values) || !array_is_list($values)) {
            return [];
        }

        $out = [];
        foreach (\array_slice($values, -self::MAX_BREADCRUMBS) as $crumb) {
            if (!\is_array($crumb) || !\is_string($crumb['message'] ?? null)) {
                continue;
            }
            $item = ['message' => mb_substr($crumb['message'], 0, 200)];
            if (\is_int($crumb['timestamp'] ?? null) || \is_float($crumb['timestamp'] ?? null)) {
                $item['timestamp'] = $crumb['timestamp'];
            }
            if (\in_array($crumb['level'] ?? null, self::LEVELS, true)) {
                $item['level'] = $crumb['level'];
            }
            if (\is_string($crumb['category'] ?? null)) {
                $item['category'] = mb_substr($crumb['category'], 0, 50);
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @return list<array{type: string, code_file: string, debug_id: string}>
     */
    private function images(mixed $debugMeta): array
    {
        $images = \is_array($debugMeta) ? ($debugMeta['images'] ?? null) : null;
        if (!\is_array($images)) {
            return [];
        }

        $out = [];
        foreach (\array_slice(array_values($images), 0, 100) as $image) {
            if (\is_array($image) && 'sourcemap' === ($image['type'] ?? null) && \is_string($image['code_file'] ?? null)
                && \is_string($image['debug_id'] ?? null) && 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $image['debug_id'])) {
                $out[] = ['type' => 'sourcemap', 'code_file' => mb_substr(self::stripQuery($image['code_file']), 0, 300), 'debug_id' => $image['debug_id']];
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, string|int|float|bool>>
     */
    private function contexts(mixed $contexts): array
    {
        if (!\is_array($contexts)) {
            return [];
        }

        $out = [];
        foreach (['browser', 'os', 'device'] as $name) {
            $context = $contexts[$name] ?? null;
            if (!\is_array($context)) {
                continue;
            }
            $flat = [];
            foreach ($context as $key => $value) {
                if (\count($flat) < 10 && \is_string($key) && 1 === preg_match('/^\w{1,32}$/', $key) && (\is_string($value) || \is_int($value) || \is_float($value) || \is_bool($value))) {
                    $flat[$key] = \is_string($value) ? mb_substr($value, 0, 100) : $value;
                }
            }
            if ([] !== $flat) {
                $out[$name] = $flat;
            }
        }

        return $out;
    }

    private static function text(string $text): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text), 0, self::MAX_TEXT);
    }

    private static function stripQuery(string $url): string
    {
        return explode('#', explode('?', $url, 2)[0], 2)[0];
    }

    private static function path(mixed $url): ?string
    {
        if (!\is_string($url)) {
            return null;
        }
        $path = parse_url($url, \PHP_URL_PATH);

        return \is_string($path) && '' !== $path ? mb_substr($path, 0, 200) : null;
    }

    private function skipLine(string $body, int $offset): int
    {
        $end = strpos($body, "\n", $offset);

        return false === $end ? \strlen($body) : $end + 1;
    }
}
