<?php

declare(strict_types=1);

namespace Ada\Cli\Tool;

/**
 * The user's Trash, handled inside the process: a rename into it, so nothing but the destination
 * (chosen here, never by the model) leaves the workspace, and `/undo` is the rename back, whatever the size.
 *
 * macOS is `~/.Trash`; Linux is the XDG Trash 1.0 layout (`files/` and `info/*.trashinfo`). Only the
 * home volume is handled: a file on another one is refused rather than copied.
 */
final class Trash
{
    private function __construct(private readonly string $files, private readonly ?string $info)
    {
    }

    /**
     * @return ?self null where no usable Trash exists: another OS, or macOS refusing the terminal a look
     *               inside `~/.Trash` (no "Full Disk Access"), which would make every deletion fail late
     */
    public static function detect(string $home, string $os, ?string $dataHome = null): ?self
    {
        if ('' === $home) {
            return null;
        }

        if ('Darwin' === $os) {
            $dir = $home.'/.Trash';

            return is_dir($dir) && false !== @scandir($dir) ? new self($dir, null) : null;
        }

        if ('Linux' !== $os) {
            return null;
        }

        $data = null !== $dataHome && '' !== $dataHome && str_starts_with($dataHome, '/') ? $dataHome : $home.'/.local/share';

        return self::at($data.'/Trash/files', $data.'/Trash/info');
    }

    /**
     * @param ?string $info the folder of `.trashinfo` files, null for a layout without them (macOS)
     */
    public static function at(string $files, ?string $info = null): ?self
    {
        foreach (array_filter([$files, $info]) as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return null;
            }
        }

        return is_writable($files) && (null === $info || is_writable($info)) ? new self(rtrim($files, '/'), null === $info ? null : rtrim($info, '/')) : null;
    }

    /**
     * Where each of these would land, in order, as {@see put()} will pick them one after the other.
     *
     * @param list<string> $absolutes
     *
     * @return list<string>
     */
    public function plan(array $absolutes): array
    {
        $taken = [];
        $destinations = [];
        foreach ($absolutes as $absolute) {
            $name = $this->free(basename($absolute), $taken);
            $taken[$name] = true;
            $destinations[] = $this->files.'/'.$name;
        }

        return $destinations;
    }

    /**
     * @return string where the item is now
     *
     * @throws ToolCallException
     */
    public function put(string $absolute): string
    {
        $parent = @stat(\dirname($absolute));
        $trash = @stat($this->files);
        if (false === $parent || false === $trash || $parent['dev'] !== $trash['dev']) {
            throw ToolCallException::because('This is on another volume than the Trash: move it there yourself, or pass permanent=true to delete it for good.');
        }

        $name = $this->free(basename($absolute), [], reserve: true);
        $target = $this->files.'/'.$name;

        // rename(2) replaces without a word: nothing already in the Trash may be lost to it
        if ((file_exists($target) || is_link($target)) || !@rename($absolute, $target)) {
            $this->release($name);

            throw ToolCallException::because('Could not move it to the Trash.');
        }

        if (null !== $this->info) {
            $this->writeInfo($name, $absolute);
        }

        return $target;
    }

    /** whether `$trashed` is directly under this Trash: an undo entry is never trusted for a path */
    public function owns(string $trashed): bool
    {
        return \dirname($trashed) === $this->files && '' !== basename($trashed);
    }

    public function forget(string $trashed): void
    {
        if (null !== $this->info && $this->owns($trashed)) {
            @unlink($this->info.'/'.basename($trashed).'.trashinfo');
        }
    }

    /**
     * @param array<string, true> $taken names already given out in this plan
     */
    private function free(string $base, array $taken, bool $reserve = false): string
    {
        $dot = strrpos($base, '.');
        [$stem, $extension] = false === $dot || 0 === $dot ? [$base, ''] : [substr($base, 0, $dot), substr($base, $dot)];

        for ($i = 1; $i < 10_000; ++$i) {
            $name = 1 === $i ? $base : $stem.' '.$i.$extension;
            if (isset($taken[$name]) || file_exists($this->files.'/'.$name) || is_link($this->files.'/'.$name)) {
                continue;
            }

            if (null === $this->info || !$reserve) {
                if (null === $this->info || !file_exists($this->info.'/'.$name.'.trashinfo')) {
                    return $name;
                }

                continue;
            }

            // the exclusive create is what reserves the name against another process
            $handle = @fopen($this->info.'/'.$name.'.trashinfo', 'x');
            if (false !== $handle) {
                fclose($handle);

                return $name;
            }
        }

        throw ToolCallException::because('The Trash holds too many items with this name.');
    }

    private function writeInfo(string $name, string $original): void
    {
        $path = implode('/', array_map('rawurlencode', explode('/', $original)));
        @file_put_contents($this->info.'/'.$name.'.trashinfo', \sprintf("[Trash Info]\nPath=%s\nDeletionDate=%s\n", $path, date('Y-m-d\TH:i:s')));
    }

    private function release(string $name): void
    {
        if (null !== $this->info) {
            @unlink($this->info.'/'.$name.'.trashinfo');
        }
    }
}
