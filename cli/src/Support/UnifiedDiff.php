<?php

declare(strict_types=1);

namespace Ada\Cli\Support;

/**
 * A deliberately cheap line diff, used both by `fs_write`'s own result and by the TUI's approval
 * card (computed straight from the proposed arguments, before the write ever runs. Strips the common prefix and suffix and renders the remaining middle as one removed block
 * and one added block: not a real LCS diff, but O(n) instead of O(n·m), which matters at the
 * ~1 MB ceiling `fs_write` allows, and produces the same result an LCS would for the overwhelming
 * majority of single-edit changes.
 */
final class UnifiedDiff
{
    public const string TRUNCATED = '… (diff truncated)';

    public static function compute(string $before, string $after, int $maxChars = 4000): string
    {
        if ($before === $after) {
            return '';
        }

        $beforeLines = explode("\n", $before);
        $afterLines = explode("\n", $after);

        [$beforeLines, $afterLines] = self::stripCommon($beforeLines, $afterLines, fromStart: true);
        [$beforeLines, $afterLines] = self::stripCommon($beforeLines, $afterLines, fromStart: false);

        $lines = [
            ...array_map(static fn (string $line): string => '-'.$line, $beforeLines),
            ...array_map(static fn (string $line): string => '+'.$line, $afterLines),
        ];

        $rendered = implode("\n", $lines);
        if (\strlen($rendered) > $maxChars) {
            return substr($rendered, 0, $maxChars)."\n".self::TRUNCATED;
        }

        return $rendered;
    }

    /**
     * The 1-based number of the first line `compute()` shows, the same in both files.
     */
    public static function firstChangedLine(string $before, string $after): int
    {
        $beforeLines = explode("\n", $before);

        return 1 + \count($beforeLines) - \count(self::stripCommon($beforeLines, explode("\n", $after), fromStart: true)[0]);
    }

    /**
     * How many lines the change removes and adds, whatever `compute()` shows of them.
     *
     * @return array{removed: int, added: int}
     */
    public static function countChanges(string $before, string $after): array
    {
        if ($before === $after) {
            return ['removed' => 0, 'added' => 0];
        }

        [$beforeLines, $afterLines] = self::stripCommon(explode("\n", $before), explode("\n", $after), fromStart: true);
        [$beforeLines, $afterLines] = self::stripCommon($beforeLines, $afterLines, fromStart: false);

        return ['removed' => \count($beforeLines), 'added' => \count($afterLines)];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return array{list<string>, list<string>}
     */
    private static function stripCommon(array $a, array $b, bool $fromStart): array
    {
        $common = 0;
        $limit = min(\count($a), \count($b));

        while ($common < $limit) {
            $indexA = $fromStart ? $common : \count($a) - 1 - $common;
            $indexB = $fromStart ? $common : \count($b) - 1 - $common;
            if ($a[$indexA] !== $b[$indexB]) {
                break;
            }
            ++$common;
        }

        if (0 === $common) {
            return [$a, $b];
        }

        if ($fromStart) {
            return [\array_slice($a, $common), \array_slice($b, $common)];
        }

        return [\array_slice($a, 0, \count($a) - $common), \array_slice($b, 0, \count($b) - $common)];
    }
}
