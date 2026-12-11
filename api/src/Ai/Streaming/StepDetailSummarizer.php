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

namespace App\Ai\Streaming;

/**
 * What a tool call was about, for the step shown in the conversation: a short hint for the line
 * ("search “weather in Lyon”", a host) and the arguments the model sent, shown when the step unfolds.
 * The hint reads a fixed set of keys; the arguments are capped and the ones that can carry a secret
 * (headers, tokens, keys) are masked. A result is never read here.
 */
final readonly class StepDetailSummarizer
{
    private const int MAX_LENGTH = 80;
    private const int MAX_VALUE_LENGTH = 500;
    private const int MAX_ARGUMENTS = 16;
    private const string SENSITIVE_KEY = '/secret|token|passw|api[_-]?key|authorization|cookie|credential|headers?/i';

    // in priority order: a file tool shows its path before its content
    private const array QUOTED_KEYS = ['query', 'q', 'prompt'];
    private const array PATH_KEYS = ['path', 'from'];
    private const array COMMAND_KEYS = ['command', 'pattern'];
    private const array PLAIN_KEYS = ['title', 'subject', 'name', 'filename', 'theme', 'skill_id', 'location', 'topic', 'feed', 'calendar', 'project', 'timezone'];
    private const array BODY_KEYS = ['task', 'content', 'text'];
    private const array DATE_KEYS = ['date', 'spent_on'];
    private const array ID_KEYS = ['id', 'issue_id'];

    /**
     * @param array<string, mixed> $arguments
     */
    public function summarize(array $arguments): ?string
    {
        if (null !== $quoted = self::firstText($arguments, self::QUOTED_KEYS)) {
            return self::quote($quoted);
        }

        $url = self::text($arguments['url'] ?? null);
        if (null !== $url) {
            $host = parse_url($url, \PHP_URL_HOST);
            if (\is_string($host) && '' !== $host) {
                return self::truncate(preg_replace('/^www\./', '', $host) ?? $host);
            }
        }

        if (null !== $path = self::firstText($arguments, self::PATH_KEYS)) {
            return self::truncate($path);
        }

        $paths = $arguments['paths'] ?? null;
        if (\is_array($paths) && null !== $first = self::text(array_values($paths)[0] ?? null)) {
            $more = \count($paths) - 1;

            return self::truncate($first).($more > 0 ? ' +'.$more : '');
        }

        if (null !== $command = self::firstText($arguments, self::COMMAND_KEYS)) {
            return self::quote($command);
        }

        if (null !== $plain = self::firstText($arguments, self::PLAIN_KEYS)) {
            return self::truncate($plain);
        }

        if (null !== $body = self::firstText($arguments, self::BODY_KEYS)) {
            return self::quote($body);
        }

        if (null !== $date = self::firstText($arguments, self::DATE_KEYS)) {
            return self::truncate($date);
        }

        foreach (self::ID_KEYS as $key) {
            if (\is_int($arguments[$key] ?? null) && $arguments[$key] > 0) {
                return '#'.$arguments[$key];
            }
        }

        return null;
    }

    /**
     * Every argument the model sent, in order, as text. A value that can carry a secret is returned as
     * null: the step says the argument was there without saying what it held.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<array{name: string, value: string|null}>
     */
    public function arguments(array $arguments): array
    {
        $list = [];
        foreach ($arguments as $name => $value) {
            if (null === $value || \count($list) >= self::MAX_ARGUMENTS) {
                continue;
            }

            $name = (string) $name;
            if (1 === preg_match(self::SENSITIVE_KEY, $name)) {
                $list[] = ['name' => $name, 'value' => null];
                continue;
            }

            $text = self::stringify($value);
            if (null !== $text) {
                $list[] = ['name' => $name, 'value' => self::truncate($text, self::MAX_VALUE_LENGTH)];
            }
        }

        return $list;
    }

    private static function stringify(mixed $value): ?string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (\is_scalar($value)) {
            return (string) $value;
        }
        if (\is_array($value)) {
            $json = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

            return false === $json ? null : $json;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $keys
     */
    private static function firstText(array $arguments, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (null !== $value = self::text($arguments[$key] ?? null)) {
                return $value;
            }
        }

        return null;
    }

    private static function quote(string $value): string
    {
        return '“'.self::truncate($value).'”';
    }

    private static function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return '' === $value ? null : $value;
    }

    private static function truncate(string $value, int $max = self::MAX_LENGTH): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1).'…' : $value;
    }
}
