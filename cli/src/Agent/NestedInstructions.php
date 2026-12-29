<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;

/**
 * The `AGENTS.md` / `CLAUDE.md` of a sub-folder, handed to the model with the first tool result that
 * touches a file there — once per conversation. Never in the prompt, which is frozen when the
 * conversation starts: what is discovered on the way travels in a tool result. The files of the
 * working directory itself are already in the starting context.
 */
final class NestedInstructions
{
    public const int MAX_LENGTH = 8_000;
    private const int MAX_FILES_PER_CALL = 3;

    /** @var array<string, array<string, true>> the files already given, by conversation */
    private array $given = [];

    public function __construct(private readonly PathGuard $pathGuard)
    {
    }

    /**
     * @param array<string, mixed> $arguments the arguments of a call that went through
     *
     * @return ?string what to add to its result, null when nothing new applies
     */
    public function for(string $conversation, array $arguments): ?string
    {
        $blocks = [];
        foreach ($this->candidates($arguments) as $relative => $resolved) {
            if (isset($this->given[$conversation][$resolved]) || \count($blocks) >= self::MAX_FILES_PER_CALL) {
                continue;
            }

            $content = trim(WorkspaceContext::withImports($this->pathGuard, (string) @file_get_contents($resolved, length: self::MAX_LENGTH * 4 + 1), \dirname($relative)));
            $this->given[$conversation][$resolved] = true;
            if ('' === $content) {
                continue;
            }

            if (mb_strlen($content) > self::MAX_LENGTH) {
                $content = mb_substr($content, 0, self::MAX_LENGTH)."\n\n[truncated: read the file for the rest]";
            }

            $blocks[] = \sprintf("Instructions of this project for everything under %s/ (from %s). Follow them there:\n\n%s", \dirname($relative), $relative, $content);
        }

        return [] === $blocks ? null : implode("\n\n", $blocks);
    }

    public function forget(string $conversation): void
    {
        unset($this->given[$conversation]);
    }

    /**
     * The instruction files between the working directory and each path the call names, outermost first.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, string> resolved path by path relative to the working directory
     */
    private function candidates(array $arguments): array
    {
        $paths = [];
        foreach ([$arguments, ...(\is_array($arguments['files'] ?? null) ? $arguments['files'] : [])] as $holder) {
            if (\is_array($holder) && \is_string($holder['path'] ?? null) && '' !== $holder['path']) {
                $paths[] = $holder['path'];
            }
        }

        $base = rtrim($this->pathGuard->base(), '/');
        $found = [];
        foreach ($paths as $path) {
            try {
                $resolved = $this->pathGuard->resolve($path);
            } catch (PathRefusedException) {
                continue;
            }

            if (!str_starts_with($resolved, $base.'/')) {
                continue;
            }

            $directory = is_dir($resolved) ? $resolved : \dirname($resolved);
            $chain = [];
            for (; $directory !== $base && str_starts_with($directory, $base.'/'); $directory = \dirname($directory)) {
                foreach (WorkspaceContext::FILES as $name) {
                    $relative = substr($directory, \strlen($base) + 1).'/'.$name;
                    try {
                        $file = $this->pathGuard->resolveOwn($relative);
                    } catch (PathRefusedException) {
                        continue;
                    }

                    // the file being read is its own result
                    if (is_file($file) && $file !== $resolved) {
                        $chain[$relative] = $file;
                    }
                }
            }

            $found += array_reverse($chain, true);
        }

        return $found;
    }
}
