<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Walk;

/**
 * The `.gitignore` rules in force at one directory: those of every directory from the workspace root
 * down to it, plus `.git/info/exclude`. The last rule that matches wins, as in git.
 */
final class IgnoreRules
{
    private const int MAX_FILE_BYTES = 65_536;

    /** a project with no ignore file at all still should not list its dependencies */
    private const string DEFAULT_RULES = "node_modules/\nvendor/\n";

    /** @var list<array{base: string, pattern: IgnorePattern}> */
    private array $rules = [];

    /**
     * @param string $directory absolute, the root itself or a directory under it
     */
    public static function forDirectory(string $root, string $directory): self
    {
        $rules = new self();
        $found = $rules->load($root.'/.git/info/exclude', '');

        $base = '';
        $found = $rules->load($root.'/.gitignore', '') || $found;
        $relative = trim(substr($directory, \strlen($root)), '/');
        foreach ('' === $relative ? [] : explode('/', $relative) as $segment) {
            $base = '' === $base ? $segment : $base.'/'.$segment;
            $found = $rules->load($root.'/'.$base.'/.gitignore', $base) || $found;
        }

        if (!$found) {
            $rules->addLines(self::DEFAULT_RULES, '');
        }

        return $rules;
    }

    /**
     * @param string $relative the directory's path from the workspace root
     */
    public function descend(string $directory, string $relative): self
    {
        $next = clone $this;
        $next->load($directory.'/.gitignore', $relative);

        return $next;
    }

    public function ignores(string $relativePath, bool $isDirectory): bool
    {
        $ignored = false;
        foreach ($this->rules as ['base' => $base, 'pattern' => $pattern]) {
            $path = $relativePath;
            if ('' !== $base) {
                if (!str_starts_with($relativePath, $base.'/')) {
                    continue;
                }
                $path = substr($relativePath, \strlen($base) + 1);
            }

            if ($pattern->matches($path, $isDirectory)) {
                $ignored = !$pattern->negated;
            }
        }

        return $ignored;
    }

    private function load(string $file, string $base): bool
    {
        if (is_link($file) || !is_file($file)) {
            return false;
        }

        $content = @file_get_contents($file, length: self::MAX_FILE_BYTES);
        if (false === $content) {
            return false;
        }

        $this->addLines($content, $base);

        return true;
    }

    private function addLines(string $content, string $base): void
    {
        foreach (explode("\n", $content) as $line) {
            $pattern = IgnorePattern::parse($line);
            if (null !== $pattern) {
                $this->rules[] = ['base' => $base, 'pattern' => $pattern];
            }
        }
    }
}
