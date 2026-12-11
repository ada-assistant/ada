<?php

declare(strict_types=1);

namespace Ada\Cli\Tool\Undo;

/**
 * What one write tool changed, with the bytes needed to put it back. Paths are the ones the call
 * named (a delete's tree: relative to the root) and are resolved again through PathGuard when the
 * change is reverted — never trusted as they were.
 */
final readonly class UndoEntry
{
    /**
     * @param ?string                                                                                             $before      content before a write (null: the file did not exist), or what a move overwrote
     * @param ?string                                                                                             $after       content a write produced: `/undo` only reverts a file still in that state
     * @param ?string                                                                                             $to          where a move went
     * @param list<string>                                                                                        $createdDirs folders a batch of moves created, deepest first: removed again if still empty
     * @param list<array{path: string, kind: 'file'|'dir'|'link', content: ?string, mode: ?int, target: ?string}> $tree        what a delete removed, children before their directory
     */
    public function __construct(
        public UndoKind $kind,
        public string $display,
        public ?string $before = null,
        public ?string $after = null,
        public ?int $mode = null,
        public ?string $to = null,
        public array $tree = [],
        public ?string $reason = null,
        public array $createdDirs = [],
    ) {
    }

    public static function irreversible(string $display, string $reason): self
    {
        return new self(UndoKind::Irreversible, $display, reason: $reason);
    }

    public function bytes(): int
    {
        $bytes = \strlen($this->before ?? '') + \strlen($this->after ?? '');
        foreach ($this->tree as $node) {
            $bytes += \strlen($node['content'] ?? '');
        }

        return $bytes;
    }

    /**
     * @return list<string>
     */
    public function files(): array
    {
        // where the Trash put an item is not something to show the model or the user
        return null === $this->to || UndoKind::Trash === $this->kind ? [$this->display] : [$this->display, $this->to];
    }
}
