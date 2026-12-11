<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Diff;

use Ada\Cli\Support\UnifiedDiff;
use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Style\Style;

/**
 * Styles the output of UnifiedDiff for the approval card: removed lines in red, added ones in green,
 * the line number of each in a dimmed margin. Every line is sanitized before it is styled, so the
 * only escape sequences in the result are the ones written here.
 */
final class DiffRenderer
{
    /**
     * @param int $firstLine the line number, in both files, of the first changed line
     */
    public static function render(string $diff, int $firstLine, bool $color): string
    {
        $lines = explode("\n", $diff);
        if (!$color) {
            return implode("\n", array_map(TerminalText::sanitize(...), $lines));
        }

        $removed = (new Style())->withColor('red');
        $added = (new Style())->withColor('green');
        $dim = (new Style())->withDim();
        $width = \strlen((string) ($firstLine + \count($lines)));

        $old = $new = $firstLine;
        $out = [];
        foreach ($lines as $line) {
            $line = TerminalText::sanitize($line);
            if (UnifiedDiff::TRUNCATED === $line) {
                $out[] = $dim->apply($line);
                continue;
            }

            $isRemoval = str_starts_with($line, '-');
            $number = $isRemoval ? $old++ : $new++;
            $out[] = $dim->apply(str_pad((string) $number, $width, ' ', \STR_PAD_LEFT)).' '.($isRemoval ? $removed : $added)->apply($line);
        }

        return implode("\n", $out);
    }
}
