<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Support\Dataless;

/**
 * `fs_read` — read-only. Refuses a binary file (finfo mime-encoding, `ext-fileinfo`) rather than
 * dumping raw bytes as "text" the model would then hallucinate over, and caps output at 12 000
 * characters with an explicit `truncated`/`next_offset` pair so the model paginates instead of
 * re-issuing the identical call (the same lesson as the server's own tool-failure wording).
 */
final class FsRead implements LocalToolInterface
{
    private const int MAX_CHARS = 16_000;
    private const int MAX_LINE_CHARS = 2000;
    private const int CHUNK_BYTES = 65_536;
    private const int MAX_LIMIT = 2000;

    /**
     * @param (\Closure(string): bool)|null $isPlaceholder a file whose content is not on this machine; defaults to Dataless
     */
    public function __construct(private readonly PathGuard $pathGuard, private readonly ?\Closure $isPlaceholder = null)
    {
    }

    public function name(): string
    {
        return 'fs_read';
    }

    public function title(): string
    {
        return 'Read a file';
    }

    public function description(): string
    {
        return 'Reads a text file, with line numbers, relative to the workspace root.';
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
                'path' => ['type' => 'string', 'description' => 'Path relative to the workspace root.'],
                'offset' => ['type' => 'integer', 'description' => 'First line to read (1-based).', 'default' => 1, 'minimum' => 1],
                'limit' => ['type' => 'integer', 'description' => 'Maximum number of lines to read. When "truncated" is true, read on from "next_offset".', 'default' => 200, 'minimum' => 1],
            ],
            'required' => ['path'],
        ];
    }

    public function call(array $arguments): string
    {
        $path = isset($arguments['path']) ? (string) $arguments['path'] : throw ToolCallException::because('"path" is required.');
        $offset = max(1, (int) ($arguments['offset'] ?? 1));
        $limit = clamp((int) ($arguments['limit'] ?? 200), 1, self::MAX_LIMIT);

        $resolved = $this->pathGuard->resolve($path);

        // PathGuard::resolve() already follows and rejects a symlink that exists at resolve time
        // (realpath() dereferences it before the containment check runs) — $resolved here is
        // therefore never itself the original symlink, only a plain path string naming where its
        // target was. This check is for the narrower window realpath() cannot cover: the target
        // being swapped for a symlink *after* resolve() returned but before file() below (which
        // does follow symlinks) opens it. A TOCTOU race against a concurrent local process, not
        // reproducible with a pre-existing symlink — see PathGuardTest for what resolve() itself
        // already covers deterministically.
        if (is_link($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is a symlink; refusing to read through it.', $path));
        }

        if (!is_file($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not a file.', $path));
        }

        // opening it would block until the whole file came over the network
        if (($this->isPlaceholder ?? Dataless::isPlaceholder(...))($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is not downloaded on this machine (cloud storage); it cannot be read until it is.', $path));
        }

        // finfo calls an empty file binary
        if (0 !== filesize($resolved) && $this->looksBinary($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" looks like a binary file; refusing to read it as text.', $path));
        }

        $handle = @fopen($resolved, 'r');
        if (false === $handle) {
            throw ToolCallException::because(\sprintf('Could not read "%s".', $path));
        }

        $rendered = '';
        $total = 0;
        $linesEmitted = 0;
        $full = false;
        foreach (self::lines($handle) as [$line, $length]) {
            ++$total;
            if ($full || $total < $offset || $linesEmitted >= $limit) {
                continue;
            }

            $text = $length > self::MAX_LINE_CHARS ? mb_strcut($line, 0, self::MAX_LINE_CHARS).\sprintf(' […line cut, %d bytes in all]', $length) : $line;
            $formatted = \sprintf("%6d\t%s\n", $total, $text);
            if (\strlen($rendered) + \strlen($formatted) > self::MAX_CHARS && $linesEmitted > 0) {
                $full = true;

                continue;
            }
            $rendered .= $formatted;
            ++$linesEmitted;
        }
        fclose($handle);

        $nextOffset = $offset + $linesEmitted;
        $truncated = $nextOffset <= $total;

        return ToolOutput::encode([
            'path' => $path,
            'content' => $rendered,
            'total_lines' => $total,
            'truncated' => $truncated,
            'next_offset' => $truncated ? $nextOffset : null,
        ]);
    }

    /**
     * Each line with its real length, read in pieces: a log of several gigabytes, or one endless
     * line, is never loaded whole. Only the start of a line longer than the cap is kept.
     *
     * @param resource $handle
     *
     * @return \Generator<int, array{string, int}>
     */
    private static function lines($handle): \Generator
    {
        $line = '';
        $length = 0;
        $open = false;

        while (false !== $chunk = fgets($handle, self::CHUNK_BYTES)) {
            $endsLine = str_ends_with($chunk, "\n");
            $piece = $endsLine ? rtrim($chunk, "\r\n") : $chunk;
            $length += \strlen($piece);
            if (\strlen($line) <= self::MAX_LINE_CHARS) {
                $line .= $piece;
            }
            $open = !$endsLine;

            if ($endsLine) {
                yield [$line, $length];
                [$line, $length] = ['', 0];
            }
        }

        if ($open) {
            yield [$line, $length];
        }
    }

    private function looksBinary(string $path): bool
    {
        $finfo = new \finfo(\FILEINFO_MIME_ENCODING);
        $encoding = $finfo->file($path);

        return 'binary' === $encoding;
    }
}
