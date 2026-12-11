<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Input;

use Ada\Cli\Support\StateFile;
use Ada\Cli\Support\XdgPaths;

/**
 * What the user typed, for ↑/↓ — kept across runs in `$XDG_STATE_HOME/ada/history`, one JSON string
 * per line (a message can span several), 0600 in a 0700 directory. Only what the user submitted:
 * never a tool's content, never a free-text answer.
 *
 * Browsing: the first previous() remembers the unsent draft, next() walks back towards it and ends
 * on it. A null path keeps the history in memory only.
 */
final class InputHistory
{
    /** @var list<string> */
    private array $entries = [];

    private ?int $cursor = null;
    private string $draft = '';

    public function __construct(
        private readonly ?string $path,
        private readonly int $max = 500,
    ) {
        $this->entries = $this->load();
    }

    public static function default(): self
    {
        return new self(XdgPaths::stateDir().'/history');
    }

    public function push(string $entry): void
    {
        $this->reset();

        if ('' === trim($entry) || ([] !== $this->entries && $entry === $this->entries[array_key_last($this->entries)])) {
            return;
        }

        $this->entries[] = $entry;

        if (\count($this->entries) > $this->max) {
            $this->entries = \array_slice($this->entries, -$this->max);
            $this->rewrite($entry);

            return;
        }

        $this->append($entry);
    }

    /**
     * @return list<string> without duplicates, the newest first
     */
    public function all(): array
    {
        return array_values(array_unique(array_reverse($this->entries)));
    }

    /**
     * @phpstan-impure moves the cursor
     *
     * @return string|null the older entry, null when there is none
     */
    public function previous(string $currentDraft): ?string
    {
        if ([] === $this->entries) {
            return null;
        }

        if (null === $this->cursor) {
            $this->draft = $currentDraft;
            $this->cursor = \count($this->entries);
        }

        $this->cursor = max(0, $this->cursor - 1);

        return $this->entries[$this->cursor];
    }

    /**
     * @return string|null the newer entry, the draft after the newest, null when not browsing
     */
    public function next(): ?string
    {
        if (null === $this->cursor) {
            return null;
        }

        ++$this->cursor;
        if ($this->cursor >= \count($this->entries)) {
            $this->cursor = null;

            return $this->draft;
        }

        return $this->entries[$this->cursor];
    }

    public function isBrowsing(): bool
    {
        return null !== $this->cursor;
    }

    public function reset(): void
    {
        $this->cursor = null;
        $this->draft = '';
    }

    /**
     * @return list<string>
     */
    private function load(): array
    {
        if (null === $this->path || !is_file($this->path)) {
            return [];
        }

        $entries = [];
        foreach (file($this->path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (\is_string($entry) && '' !== $entry) {
                $entries[] = $entry;
            }
        }

        return \array_slice($entries, -$this->max);
    }

    private function append(string $entry): void
    {
        if (null === $this->path || !$this->prepareDirectory()) {
            return;
        }

        $this->write(self::encode($entry), \FILE_APPEND);
    }

    private function rewrite(string $latest): void
    {
        if (null === $this->path || !$this->prepareDirectory()) {
            return;
        }

        // another ada may have appended since this one loaded: keep what is on disk, not only our memory
        $path = $this->path;
        try {
            StateFile::locked($path, function () use ($path, $latest): void {
                $onDisk = $this->load();
                if ([] === $onDisk) {
                    $onDisk = \array_slice($this->entries, 0, -1);
                }
                $merged = \array_slice([...$onDisk, $latest], -$this->max);
                $this->entries = $merged;
                StateFile::write($path, implode('', array_map(self::encode(...), $merged)));
            });
        } catch (\RuntimeException) {
            // a history that cannot be saved must never break the chat
        }
    }

    private function write(string $data, int $flags): void
    {
        \assert(null !== $this->path);

        $previousUmask = umask(0177);
        try {
            // a history that cannot be saved must never break the chat
            @file_put_contents($this->path, $data, $flags | \LOCK_EX);
        } finally {
            umask($previousUmask);
        }

        // umask alone does not cover a pre-existing, more permissive file
        @chmod($this->path, 0600);
    }

    private function prepareDirectory(): bool
    {
        \assert(null !== $this->path);

        $dir = \dirname($this->path);

        return is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir);
    }

    private static function encode(string $entry): string
    {
        return json_encode($entry, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }
}
