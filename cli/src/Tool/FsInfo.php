<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Support\Dataless;

/**
 * `fs_info` — read-only. What a file name does not tell: its real type (from the content, through
 * `finfo`), size, dates, image dimensions and, on request, a SHA-256 to find duplicates. A path the policy
 * refuses is reported for that entry alone, in words that do not say whether the file exists; a symlink
 * is described as a link and never followed.
 */
final class FsInfo implements LocalToolInterface
{
    public const int MAX_PATHS = 50;
    public const int HASH_BYTES = 256 * 1024 * 1024;
    private const float HASH_SECONDS = 8.0;

    public function __construct(private readonly PathGuard $pathGuard, private readonly int $hashBytes = self::HASH_BYTES, private readonly float $hashSeconds = self::HASH_SECONDS, private readonly ?\Closure $isPlaceholder = null)
    {
    }

    public function name(): string
    {
        return 'fs_info';
    }

    public function title(): string
    {
        return 'File information';
    }

    public function description(): string
    {
        return 'Type (from the content), size, dates and image dimensions of up to '.self::MAX_PATHS.' files or directories, relative to the workspace root. Pass hash to also get a SHA-256, to find duplicates.';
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
                'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '1 to '.self::MAX_PATHS.' files or directories.'],
                'hash' => ['type' => 'boolean', 'description' => 'Also return a SHA-256 of each file.', 'default' => false],
            ],
            'required' => ['paths'],
        ];
    }

    public function call(array $arguments): string
    {
        $paths = $arguments['paths'] ?? null;
        if (!\is_array($paths) || !array_is_list($paths) || [] === $paths || \count($paths) > self::MAX_PATHS) {
            throw ToolCallException::because(\sprintf('"paths" must hold 1 to %d paths.', self::MAX_PATHS));
        }

        $hash = true === ($arguments['hash'] ?? false);
        $budget = $this->hashBytes;
        $deadline = microtime(true) + $this->hashSeconds;
        $finfo = new \finfo(\FILEINFO_MIME_TYPE);

        $files = [];
        foreach ($paths as $path) {
            if (!\is_string($path) || '' === $path) {
                throw ToolCallException::because('"paths" must hold non-empty strings.');
            }

            $files[] = $this->describe($path, $finfo, $hash, $budget, $deadline);
        }

        return ToolOutput::encode(['files' => $files]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(string $path, \finfo $finfo, bool $hash, int &$budget, float $deadline): array
    {
        try {
            $absolute = FsDelete::locate($this->pathGuard, $path);
        } catch (PathRefusedException) {
            return ['path' => $path, 'error' => 'refused by local policy'];
        }

        $stat = @lstat($absolute);
        if (false === $stat) {
            return ['path' => $path, 'error' => 'does not exist'];
        }

        $info = ['path' => $path, 'type' => 'file', 'size' => 0, 'mtime' => date(\DATE_ATOM, $stat['mtime'])];
        if (is_link($absolute)) {
            return ['type' => 'link'] + $info;
        }

        if (is_dir($absolute)) {
            return ['type' => 'directory'] + $info;
        }

        $info['size'] = (int) $stat['size'];

        // its type and hash would mean opening it, which blocks until it is downloaded
        if (($this->isPlaceholder ?? Dataless::isPlaceholder(...))($absolute)) {
            return $info + ['mime' => null, 'error' => 'not downloaded'] + ($hash ? ['sha256' => null] : []);
        }

        $mime = @$finfo->file($absolute);
        $info['mime'] = false === $mime ? null : $mime;

        if (\is_string($mime) && str_starts_with($mime, 'image/') && false !== ($image = @getimagesize($absolute))) {
            $info['width'] = $image[0];
            $info['height'] = $image[1];
        }

        if ($hash) {
            if ($info['size'] > $budget || microtime(true) > $deadline) {
                $info['sha256'] = null;
                $info['error'] = 'hash budget reached';
            } else {
                $budget -= $info['size'];
                $sum = @hash_file('sha256', $absolute);
                $info['sha256'] = false === $sum ? null : $sum;
            }
        }

        return $info;
    }
}
