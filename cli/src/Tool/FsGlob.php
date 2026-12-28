<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Tool\Walk\WalkOptions;
use Ada\Cli\Tool\Walk\WorkspaceWalker;

/**
 * `fs_glob` — finds files by name pattern (`src/**\/*Test.php`) with no depth limit, where `fs_list`
 * stops at five levels. Read-only; it never follows a symlink and never names a deny-listed file.
 */
final class FsGlob implements LocalToolInterface
{
    private const int DEFAULT_MAX_RESULTS = 100;
    private const int HARD_MAX_RESULTS = 500;
    private const int MAX_SCANNED = 20_000;

    private readonly WorkspaceWalker $walker;

    public function __construct(private readonly PathGuard $pathGuard)
    {
        $this->walker = new WorkspaceWalker($pathGuard);
    }

    public function name(): string
    {
        return 'fs_glob';
    }

    public function title(): string
    {
        return 'Find files';
    }

    public function description(): string
    {
        return 'Finds files by name pattern under a path, relative to the workspace root. "*" matches within a directory, "**" across directories, "{a,b}" alternatives. '
            .'Honours .gitignore (and skips .git); set include_ignored to see everything.';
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
                'pattern' => ['type' => 'string', 'description' => 'Glob relative to "path", e.g. "**/*.php" or "src/**/*Test.php".'],
                'path' => ['type' => 'string', 'description' => 'Directory to search, relative to the workspace root.', 'default' => '.'],
                'offset' => ['type' => 'integer', 'description' => 'Matches to skip (next_offset).', 'default' => 0, 'minimum' => 0],
                'max_results' => ['type' => 'integer', 'description' => 'Maximum number of files to return.', 'default' => self::DEFAULT_MAX_RESULTS, 'minimum' => 1],
                'include_ignored' => ['type' => 'boolean', 'description' => 'Also return files that .gitignore excludes.', 'default' => false],
            ],
            'required' => ['pattern'],
        ];
    }

    public function call(array $arguments): string
    {
        $pattern = isset($arguments['pattern']) ? (string) $arguments['pattern'] : throw ToolCallException::because('"pattern" is required.');
        if ('' === trim($pattern)) {
            throw ToolCallException::because('"pattern" must not be empty.');
        }

        $path = (string) ($arguments['path'] ?? '.');
        $offset = max(0, (int) ($arguments['offset'] ?? 0));
        $maxResults = clamp((int) ($arguments['max_results'] ?? self::DEFAULT_MAX_RESULTS), 1, self::HARD_MAX_RESULTS);

        $resolved = $this->pathGuard->resolve($path);
        if (!is_dir($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not a directory.', $path));
        }

        $regex = self::toRegex($pattern);
        $files = [];
        $scanTruncated = false;
        $options = new WalkOptions(includeHidden: true, includeIgnored: (bool) ($arguments['include_ignored'] ?? false));
        $ignoredSkipped = $this->walker->walk($resolved, $options, static function (string $absolute, string $display, bool $isDirectory) use ($regex, &$files, &$scanTruncated): bool {
            if ($isDirectory || 1 !== preg_match($regex, $display)) {
                return true;
            }
            if (\count($files) >= self::MAX_SCANNED) {
                $scanTruncated = true;

                return false;
            }
            $files[] = $display;

            return true;
        });
        // every match is collected and sorted first, so a page is stable whatever the walk order was
        sort($files);

        // from the workspace root, so that a result can be handed to another tool as it is
        $base = rtrim($this->pathGuard->base(), '/');
        $prefix = str_starts_with($resolved, $base.'/') ? substr($resolved, \strlen($base) + 1).'/' : ('/' === $base || $resolved === $base ? '' : $resolved.'/');

        $total = \count($files);
        $page = array_map(static fn (string $file): string => $prefix.$file, \array_slice($files, $offset, $maxResults));
        $next = $offset + \count($page);

        return ToolOutput::encode([
            'pattern' => $pattern,
            'files' => $page,
            'total' => $total,
            'truncated' => $next < $total || $scanTruncated || $this->walker->limitReached(),
            'next_offset' => $next < $total ? $next : null,
            'ignored_skipped' => $ignoredSkipped,
        ]);
    }

    public static function toRegex(string $glob): string
    {
        $regex = '';
        $length = \strlen($glob);
        $braces = 0;

        for ($i = 0; $i < $length; ++$i) {
            $char = $glob[$i];

            switch ($char) {
                case '*':
                    if ('*' === ($glob[$i + 1] ?? '')) {
                        // "**/" also matches no directory at all
                        if ('/' === ($glob[$i + 2] ?? '')) {
                            $regex .= '(?:.*/)?';
                            $i += 2;
                        } else {
                            $regex .= '.*';
                            ++$i;
                        }
                    } else {
                        $regex .= '[^/]*';
                    }
                    break;
                case '?':
                    $regex .= '[^/]';
                    break;
                case '{':
                    ++$braces;
                    $regex .= '(?:';
                    break;
                case '}':
                    if ($braces > 0) {
                        --$braces;
                        $regex .= ')';
                    } else {
                        $regex .= '\}';
                    }
                    break;
                case ',':
                    $regex .= $braces > 0 ? '|' : ',';
                    break;
                default:
                    $regex .= preg_quote($char, '#');
            }
        }

        // an unclosed "{" would make the regex invalid: close what is open
        $regex .= str_repeat(')', $braces);

        return '#^'.$regex.'$#';
    }
}
