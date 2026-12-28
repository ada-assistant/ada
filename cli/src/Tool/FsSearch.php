<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Support\Dataless;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * `fs_search` — read-only. Shells out to `rg` when it is on the `PATH` (PHP with strict bounds is the fallback,
 * `rg` an accelerator when present) — `rg` already respects
 * `.gitignore` and skips binaries, which the PHP fallback below has to do by hand.
 */
final class FsSearch implements LocalToolInterface
{
    private const int DEFAULT_MAX_RESULTS = 50;
    private const int HARD_MAX_RESULTS = 200;
    private const int MAX_SCANNED_FILE_BYTES = 2_000_000;
    private const int MAX_LINE_CHARS = 400;
    private const int MAX_CONTEXT_LINES = 5;

    private readonly WorkspaceWalker $walker;

    public function __construct(
        private readonly PathGuard $pathGuard,
        private readonly ExecutableFinder $executableFinder = new ExecutableFinder(),
        /** @var (\Closure(string): bool)|null a file whose content is not on this machine; defaults to Dataless */
        private readonly ?\Closure $isPlaceholder = null,
    ) {
        $this->walker = new WorkspaceWalker($pathGuard);
    }

    public function name(): string
    {
        return 'fs_search';
    }

    public function title(): string
    {
        return 'Search files';
    }

    public function description(): string
    {
        return 'Searches file contents for a pattern (literal, or a regex with is_regex) in a directory or a single file. Hidden files are searched, '
            .'`.git` and what .gitignore excludes are not. Each result gives the file (relative to the workspace root), the line and its text.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'pattern' => ['type' => 'string', 'description' => 'The text to search for — a literal substring unless is_regex is true.'],
                'is_regex' => ['type' => 'boolean', 'description' => 'Treat "pattern" as a regular expression body (no delimiters) instead of a literal substring.', 'default' => false],
                'case_insensitive' => ['type' => 'boolean', 'description' => 'Ignore case.', 'default' => false],
                'path' => ['type' => 'string', 'description' => 'Directory or file to search, relative to the workspace root.', 'default' => '.'],
                'glob' => ['type' => ['string', 'null'], 'description' => 'Restrict to files matching this glob: a name ("*.php") or a path from the searched directory ("src/**/*.ts").', 'default' => null],
                'context' => ['type' => 'integer', 'description' => \sprintf('Lines to show before and after each match (0 to %d).', self::MAX_CONTEXT_LINES), 'default' => 0, 'minimum' => 0],
                'max_results' => ['type' => 'integer', 'description' => 'Maximum number of matches to return.', 'default' => self::DEFAULT_MAX_RESULTS, 'minimum' => 1],
                'include_ignored' => ['type' => 'boolean', 'description' => 'Also search files that .gitignore excludes.', 'default' => false],
            ],
            'required' => ['pattern'],
        ];
    }

    public function call(array $arguments): string
    {
        $pattern = isset($arguments['pattern']) ? (string) $arguments['pattern'] : throw ToolCallException::because('"pattern" is required.');
        if ('' === $pattern) {
            throw ToolCallException::because('"pattern" must not be empty.');
        }
        $isRegex = (bool) ($arguments['is_regex'] ?? false);
        $caseInsensitive = (bool) ($arguments['case_insensitive'] ?? false);
        $path = (string) ($arguments['path'] ?? '.');
        $glob = isset($arguments['glob']) && '' !== $arguments['glob'] ? (string) $arguments['glob'] : null;
        $context = clamp((int) ($arguments['context'] ?? 0), 0, self::MAX_CONTEXT_LINES);
        $maxResults = clamp((int) ($arguments['max_results'] ?? self::DEFAULT_MAX_RESULTS), 1, self::HARD_MAX_RESULTS);
        $includeIgnored = (bool) ($arguments['include_ignored'] ?? false);

        $resolved = $this->pathGuard->resolve($path);
        if (!is_dir($resolved) && !is_file($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" does not exist.', $path));
        }

        // validated here for both engines: ripgrep's own message would name a syntax the model did not write
        $regex = self::asRegex($pattern, $isRegex, $caseInsensitive);

        if (is_file($resolved)) {
            $results = $this->searchFile($resolved, $regex, $maxResults);
        } else {
            $ripgrep = $this->executableFinder->find('rg');
            $results = (null === $ripgrep ? null : $this->searchWithRipgrep($ripgrep, $resolved, $pattern, $isRegex, $caseInsensitive, $glob, $maxResults, $includeIgnored))
                // also what answers a pattern ripgrep's own syntax refuses (a look-around, a backreference)
                ?? $this->searchWithPhp($resolved, $regex, $glob, $maxResults, $includeIgnored);
        }

        $truncated = \count($results) >= $maxResults || $this->walker->limitReached();
        $results = \array_slice($results, 0, $maxResults);

        $base = rtrim($this->pathGuard->base(), '/').'/';
        $shown = [];
        foreach ($results as $result) {
            $entry = [
                // from the workspace root, so that the path can be handed to fs_read as it is
                'file' => str_starts_with($result['file'], $base) ? substr($result['file'], \strlen($base)) : $result['file'],
                'line' => $result['line'],
                'text' => self::clip($result['text']),
            ];
            if ($context > 0) {
                $entry['context'] = self::contextOf($result['file'], $result['line'], $context);
            }
            $shown[] = $entry;
        }

        return ToolOutput::encode(['pattern' => $pattern, 'results' => $shown, 'truncated' => $truncated]);
    }

    /**
     * @return list<array{file: string, line: int, text: string}>|null absolute paths; null when ripgrep could not run the search
     */
    private function searchWithRipgrep(string $binary, string $root, string $pattern, bool $isRegex, bool $caseInsensitive, ?string $glob, int $maxResults, bool $includeIgnored): ?array
    {
        $args = [$binary, '--line-number', '--no-heading', '--null', '--hidden', '--color', 'never', '--max-count', (string) $maxResults, '--max-filesize', (string) self::MAX_SCANNED_FILE_BYTES];
        if (!$isRegex) {
            // ripgrep treats its pattern as a regex by default — without this, a literal search
            // for e.g. "a.b" or "1.2.3" would silently also match "aXb"/"1X2X3"
            $args[] = '--fixed-strings';
        }
        if ($caseInsensitive) {
            $args[] = '--ignore-case';
        }
        if ($includeIgnored) {
            $args[] = '--no-ignore';
        }
        $args[] = '--glob';
        $args[] = '!.git';
        foreach ($this->pathGuard->denyPatterns() as $denied) {
            // a scan-time optimization only — ripgrep's own glob syntax handles a trailing "/" as
            // a directory-only exclusion, so this is a reasonable translation for every pattern,
            // but the result is still filtered below regardless of whether this excluded it
            $args[] = '--glob';
            $args[] = '!'.$denied;
        }
        if (null !== $glob) {
            $args[] = '--glob';
            $args[] = $glob;
        }
        $args[] = '--';
        $args[] = $pattern;
        $args[] = '.';

        $process = new Process($args, $root);
        $process->run();

        // 0 is a match, 1 none; anything else is a pattern or a glob ripgrep refused
        if ($process->getExitCode() > 1 && '' === trim($process->getOutput())) {
            return null;
        }

        $results = [];
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (!str_contains($line, "\0")) {
                continue;
            }

            [$file, $rest] = explode("\0", $line, 2);
            [$lineNumber, $text] = array_pad(explode(':', $rest, 2), 2, '');
            $absolute = $root.'/'.(str_starts_with($file, './') ? substr($file, 2) : $file);

            // the glob exclusions above are best-effort (a directory-style pattern doesn't always
            // translate cleanly); this is the actual guarantee that a deny-listed file's content
            // never reaches the model, whatever rg did or didn't exclude on its own
            if ($this->pathGuard->isDenied($absolute)) {
                continue;
            }

            $results[] = ['file' => $absolute, 'line' => (int) $lineNumber, 'text' => rtrim($text, "\r")];

            if (\count($results) >= $maxResults) {
                break;
            }
        }

        return $results;
    }

    /**
     * @return list<array{file: string, line: int, text: string}> absolute paths
     */
    private function searchWithPhp(string $root, string $regex, ?string $glob, int $maxResults, bool $includeIgnored): array
    {
        $results = [];

        $this->walker->walk($root, new WalkOptions(includeHidden: true, includeIgnored: $includeIgnored), function (string $absolute, string $relative, bool $isDirectory) use ($regex, $glob, $maxResults, &$results): bool {
            if ($isDirectory) {
                return true;
            }
            // a glob with a slash names a path, as it does for ripgrep
            if (null !== $glob && !(str_contains($glob, '/') ? 1 === preg_match(FsGlob::toRegex($glob), $relative) : fnmatch($glob, basename($absolute)))) {
                return true;
            }

            array_push($results, ...$this->searchFile($absolute, $regex, $maxResults - \count($results)));

            return \count($results) < $maxResults;
        });

        return $results;
    }

    /**
     * @return list<array{file: string, line: int, text: string}>
     */
    private function searchFile(string $absolute, string $regex, int $maxResults): array
    {
        if ((int) @filesize($absolute) > self::MAX_SCANNED_FILE_BYTES || ($this->isPlaceholder ?? Dataless::isPlaceholder(...))($absolute)) {
            return [];
        }

        $handle = @fopen($absolute, 'r');
        if (false === $handle) {
            return [];
        }

        $results = [];
        $lineNumber = 0;
        while (\count($results) < $maxResults && false !== ($line = fgets($handle))) {
            ++$lineNumber;
            if (1 === $lineNumber && str_contains($line, "\0")) {
                break;
            }
            if (1 === preg_match($regex, $line)) {
                $results[] = ['file' => $absolute, 'line' => $lineNumber, 'text' => rtrim($line, "\r\n")];
            }
        }
        fclose($handle);

        return $results;
    }

    // the lines around a match, numbered, the match marked
    private static function contextOf(string $absolute, int $line, int $context): string
    {
        if ((int) @filesize($absolute) > self::MAX_SCANNED_FILE_BYTES || false === $lines = @file($absolute, \FILE_IGNORE_NEW_LINES)) {
            return '';
        }

        $shown = '';
        for ($number = max(1, $line - $context); $number <= min(\count($lines), $line + $context); ++$number) {
            $shown .= \sprintf("%d%s %s\n", $number, $number === $line ? '>' : ':', self::clip($lines[$number - 1]));
        }

        return $shown;
    }

    // one minified line must not fill the whole answer
    private static function clip(string $text): string
    {
        return mb_strlen($text) > self::MAX_LINE_CHARS ? mb_substr($text, 0, self::MAX_LINE_CHARS).' […]' : $text;
    }

    /**
     * `is_regex` is an explicit choice the caller makes, not sniffed from the pattern's shape —
     * the previous heuristic ("looks delimited, and preg_match() accepts it as one") silently
     * reinterpreted a literal search like "#TODO#" or "_foo_" as a regex, matching something
     * other than what was asked for.
     */
    private static function asRegex(string $pattern, bool $isRegex, bool $caseInsensitive): string
    {
        $flags = $caseInsensitive ? 'i' : '';
        if (!$isRegex) {
            return '/'.preg_quote($pattern, '/').'/'.$flags;
        }

        // the caller supplies the regex *body*, with no delimiters of its own — escape any "/"
        // in it before wrapping, rather than asking the model to know which delimiter this tool
        // picked and to escape it accordingly
        $regex = '/'.preg_replace('~(?<!\\\\)/~', '\/', $pattern).'/'.$flags;

        error_clear_last();
        if (false === @preg_match($regex, '')) {
            $reason = preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', error_get_last()['message'] ?? 'invalid');

            throw ToolCallException::because(\sprintf('"pattern" is not a valid regular expression (%s). For a literal text, leave is_regex out.', $reason));
        }

        return $regex;
    }
}
