<?php

declare(strict_types=1);

namespace Ada\Cli\Tui;

/**
 * Short, human forms of what the screen shows more than once.
 */
final class Display
{
    public static function host(string $server): string
    {
        $host = parse_url($server, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? $host : $server;
    }

    public static function abbreviateHome(string $path): string
    {
        $home = getenv('HOME');
        if (!\is_string($home) || '' === $home) {
            return $path;
        }

        $home = rtrim($home, '/');

        return $path === $home || str_starts_with($path, $home.'/') ? '~'.substr($path, \strlen($home)) : $path;
    }

    /**
     * "850", "1.5k", "14k", "1.2M": a token count in the room of a status line.
     */
    public static function tokens(int $count): string
    {
        $trim = static fn (float $value): string => rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return match (true) {
            $count < 1000 => (string) max(0, $count),
            $count < 10_000 => $trim($count / 1000).'k',
            $count < 999_500 => ((int) round($count / 1000)).'k',
            default => $trim($count / 1_000_000).'M',
        };
    }

    /**
     * "just now", "5 min ago", "3 h ago", "2 d ago", the date past a month; null when unknown.
     */
    public static function ago(?string $iso8601, float $now): ?string
    {
        if (null === $iso8601) {
            return null;
        }

        try {
            $then = (new \DateTimeImmutable($iso8601))->getTimestamp();
        } catch (\Exception) {
            return null;
        }

        $seconds = max(0, (int) $now - $then);

        return match (true) {
            $seconds < 60 => 'just now',
            $seconds < 3600 => \sprintf('%d min ago', intdiv($seconds, 60)),
            $seconds < 86400 => \sprintf('%d h ago', intdiv($seconds, 3600)),
            $seconds < 30 * 86400 => \sprintf('%d d ago', intdiv($seconds, 86400)),
            default => gmdate('Y-m-d', $then),
        };
    }
}
