<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Walk;

/**
 * One line of a `.gitignore`, compiled. Matched against a path relative to the directory the file
 * lives in; a path under an ignored directory is never asked about, since the walker does not descend.
 */
final readonly class IgnorePattern
{
    private function __construct(
        private string $regex,
        public bool $negated,
        private bool $directoriesOnly,
    ) {
    }

    public static function parse(string $line): ?self
    {
        $line = rtrim($line, "\r\n");
        // trailing spaces are dropped unless escaped
        $line = (string) preg_replace('/(?<!\\\\)\s+$/', '', $line);
        if ('' === $line || str_starts_with($line, '#')) {
            return null;
        }

        $negated = str_starts_with($line, '!');
        if ($negated) {
            $line = substr($line, 1);
        }

        $directoriesOnly = str_ends_with($line, '/');
        $line = rtrim($line, '/');
        if ('' === $line) {
            return null;
        }

        $anchored = str_contains($line, '/');
        $line = ltrim($line, '/');

        return new self(($anchored ? '#^' : '#^(?:.*/)?').self::translate($line).'$#', $negated, $directoriesOnly);
    }

    public function matches(string $relativePath, bool $isDirectory): bool
    {
        return (!$this->directoriesOnly || $isDirectory) && 1 === preg_match($this->regex, $relativePath);
    }

    private static function translate(string $glob): string
    {
        $regex = '';
        $length = \strlen($glob);

        for ($i = 0; $i < $length; ++$i) {
            $char = $glob[$i];

            if ('\\' === $char && $i + 1 < $length) {
                $regex .= preg_quote($glob[++$i], '#');
            } elseif ('*' === $char && '*' === ($glob[$i + 1] ?? '')) {
                if ('/' === ($glob[$i + 2] ?? '')) {
                    $regex .= '(?:.*/)?';
                    $i += 2;
                } else {
                    $regex .= '.*';
                    ++$i;
                }
            } elseif ('*' === $char) {
                $regex .= '[^/]*';
            } elseif ('?' === $char) {
                $regex .= '[^/]';
            } elseif ('[' === $char && false !== ($end = strpos($glob, ']', $i + 2))) {
                $class = substr($glob, $i + 1, $end - $i - 1);
                $regex .= '['.('!' === $class[0] ? '^'.substr($class, 1) : $class).']';
                $i = $end;
            } else {
                $regex .= preg_quote($char, '#');
            }
        }

        return $regex;
    }
}
