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
        return 'Searches file contents for a pattern (regex or literal) under a path, relative to the workspace root.';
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
                'is_regex' => ['type' => 'boolean', 'description' => 'Treat "pattern" as a PCRE regex body (no delimiters) instead of a literal substring.', 'default' => false],
                'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root.', 'default' => '.'],
                'glob' => ['type' => ['string', 'null'], 'description' => 'Restrict to files matching this glob, e.g. "*.php".', 'default' => null],
                'max_results' => ['type' => 'integer', 'description' => 'Maximum number of matches to return.', 'default' => self::DEFAULT_MAX_RESULTS, 'minimum' => 1],
                'include_ignored' => ['type' => 'boolean', 'description' => 'Also search files that .gitignore excludes.', 'default' => false],
            ],
            'required' => ['pattern'],
        ];
    }

    public function call(array $arguments): string
    {
        $pattern = isset($arguments['pattern']) ? (string) $arguments['pattern'] : throw ToolCallException::because('"pattern" is required.');
        $isRegex = (bool) ($arguments['is_regex'] ?? false);
        $path = (string) ($arguments['path'] ?? '.');
        $glob = isset($arguments['glob']) ? (string) $arguments['glob'] : null;
        $maxResults = clamp((int) ($arguments['max_results'] ?? self::DEFAULT_MAX_RESULTS), 1, self::HARD_MAX_RESULTS);
        $includeIgnored = (bool) ($arguments['include_ignored'] ?? false);

        $resolved = $this->pathGuard->resolve($path);
        if (!is_dir($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not a directory.', $path));
        }

        $ripgrep = $this->executableFinder->find('rg');
        $results = null !== $ripgrep
            ? $this->searchWithRipgrep($ripgrep, $resolved, $pattern, $isRegex, $glob, $maxResults, $includeIgnored)
            : $this->searchWithPhp($resolved, $pattern, $isRegex, $glob, $maxResults, $includeIgnored);

        return ToolOutput::encode([
            'pattern' => $pattern,
            'results' => \array_slice($results, 0, $maxResults),
            'truncated' => \count($results) >= $maxResults || (null === $ripgrep && $this->walker->limitReached()),
        ]);
    }

    /**
     * @return list<array{file: string, line: int, text: string}>
     */
    private function searchWithRipgrep(string $binary, string $root, string $pattern, bool $isRegex, ?string $glob, int $maxResults, bool $includeIgnored): array
    {
        $args = [$binary, '--line-number', '--no-heading', '--color', 'never', '--max-count', (string) $maxResults];
        if (!$isRegex) {
            // ripgrep treats its pattern as a regex by default — without this, a literal search
            // for e.g. "a.b" or "1.2.3" would silently also match "aXb"/"1X2X3"
            $args[] = '--fixed-strings';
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

        $results = [];
        foreach (explode("\n", trim($process->getOutput())) as $line) {
            if ('' === $line) {
                continue;
            }

            [$file, $lineNumber, $text] = array_pad(explode(':', $line, 3), 3, '');
            $file = ltrim($file, './');

            // the glob exclusions above are best-effort (a directory-style pattern doesn't always
            // translate cleanly); this is the actual guarantee that a deny-listed file's content
            // never reaches the model, whatever rg did or didn't exclude on its own
            if ($this->pathGuard->isDenied($root.'/'.$file)) {
                continue;
            }

            $results[] = ['file' => $file, 'line' => (int) $lineNumber, 'text' => $text];

            if (\count($results) >= $maxResults) {
                break;
            }
        }

        return $results;
    }

    /**
     * @return list<array{file: string, line: int, text: string}>
     */
    private function searchWithPhp(string $root, string $pattern, bool $isRegex, ?string $glob, int $maxResults, bool $includeIgnored): array
    {
        $regex = self::asRegex($pattern, $isRegex);
        $results = [];

        $this->walker->walk($root, new WalkOptions(includeIgnored: $includeIgnored), function (string $absolute, string $relative, bool $isDirectory) use ($regex, $glob, $maxResults, &$results): bool {
            if ($isDirectory || (null !== $glob && !fnmatch($glob, basename($absolute))) || (int) @filesize($absolute) > self::MAX_SCANNED_FILE_BYTES || ($this->isPlaceholder ?? Dataless::isPlaceholder(...))($absolute)) {
                return true;
            }

            $handle = @fopen($absolute, 'r');
            if (false === $handle) {
                return true;
            }

            $lineNumber = 0;
            while (false !== ($line = fgets($handle)) && \count($results) < $maxResults) {
                ++$lineNumber;
                if (1 === preg_match($regex, $line)) {
                    $results[] = ['file' => $relative, 'line' => $lineNumber, 'text' => rtrim($line, "\r\n")];
                }
            }
            fclose($handle);

            return \count($results) < $maxResults;
        });

        return $results;
    }

    /**
     * `is_regex` is an explicit choice the caller makes, not sniffed from the pattern's shape —
     * the previous heuristic ("looks delimited, and preg_match() accepts it as one") silently
     * reinterpreted a literal search like "#TODO#" or "_foo_" as a regex, matching something
     * other than what was asked for.
     */
    private static function asRegex(string $pattern, bool $isRegex): string
    {
        if (!$isRegex) {
            return '/'.preg_quote($pattern, '/').'/';
        }

        // the caller supplies the regex *body*, with no delimiters of its own — escape any "/"
        // in it before wrapping, rather than asking the model to know which delimiter this tool
        // picked and to escape it accordingly
        $regex = '/'.str_replace('/', '\/', $pattern).'/';

        if (false === @preg_match($regex, '')) {
            throw ToolCallException::because('"pattern" is not a valid regular expression.');
        }

        return $regex;
    }
}
