<?php

declare(strict_types=1);

namespace Ada\Cli\Policy;

/**
 * One "don't ask again": every file edit — `fs_write` or `fs_edit` (empty prefix, session only), every move that
 * overwrites nothing (`fs_move`, session only), or every `shell_run`
 * command segment starting with these exact words. A rule made for a networked call covers an
 * offline one too, never the reverse.
 */
final readonly class PermissionRule
{
    public const string FS_WRITE = 'fs_write';
    public const string FS_MOVE = 'fs_move';
    public const string SHELL_RUN = 'shell_run';

    /**
     * @param list<string> $prefix
     */
    public function __construct(
        public string $tool,
        public array $prefix,
        public bool $network,
        public bool $persistent,
    ) {
    }

    /** `fs_edit` shares the "all file edits" rule of `fs_write`: both change a file the user has just reviewed */
    public static function isFileEdit(string $tool): bool
    {
        return self::FS_WRITE === $tool || 'fs_edit' === $tool;
    }

    /** a tool of a local MCP server: its rule covers every call of that one tool, for the session */
    public static function isServerTool(string $tool): bool
    {
        return str_starts_with($tool, 'x_');
    }

    public function describe(): string
    {
        if (self::isServerTool($this->tool)) {
            return \sprintf('all calls of `%s`', $this->tool);
        }

        if (self::FS_WRITE === $this->tool) {
            return 'all file edits';
        }

        if (self::FS_MOVE === $this->tool) {
            return 'all moves that overwrite nothing';
        }

        return \sprintf('`%s …`%s', implode(' ', $this->prefix), $this->network ? ' (with network)' : '');
    }

    /**
     * @return array{tool: string, prefix: list<string>, network: bool}
     */
    public function toArray(): array
    {
        return ['tool' => $this->tool, 'prefix' => $this->prefix, 'network' => $this->network];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $tool = $data['tool'] ?? null;
        $prefix = $data['prefix'] ?? null;
        if (self::SHELL_RUN !== $tool || !\is_array($prefix) || [] === $prefix || $prefix !== array_filter($prefix, static fn (mixed $word): bool => \is_string($word) && '' !== $word)) {
            return null;
        }

        return new self(self::SHELL_RUN, array_values($prefix), true === ($data['network'] ?? false), persistent: true);
    }
}
