<?php

declare(strict_types=1);

namespace Ada\Cli\Tui\Transcript;

use Ada\Cli\Tui\TerminalText;
use Symfony\Component\Tui\Style\Style;

/**
 * What a tool call looks like in the transcript:
 *
 *     ⏺ fs_read(src/Foo.php)
 *       └ 42 lines · 12 ms
 *
 * A running call may show the last lines it printed, dimmed under the line (a build, a test run):
 *
 *     ⏺ shell_run(make test)
 *       │ PHPUnit 13.5
 *       │ ........ 40 / 207
 *
 * ⏺ is yellow while it runs, green when done, red on error; a call with no result to report (a tool
 * the server runs) is a green ✓ line. Everything is sanitized: the label comes from the server, the
 * detail and the summary from model-chosen arguments.
 */
final class ToolActivityLine
{
    private const int MAX_DETAIL_LENGTH = 120;
    private const int MAX_OUTPUT_LINE_LENGTH = 120;

    /**
     * @param list<string> $output
     */
    public static function format(ToolState $state, string $label, ?string $detail, ?string $summary, ?float $durationMs, array $output = []): string
    {
        $dot = match (true) {
            ToolState::Running === $state => self::color('yellow', '⏺'),
            ToolState::Error === $state => self::color('red', '⏺'),
            null === $summary => self::color('green', '✓'),
            default => self::color('green', '⏺'),
        };

        $head = $dot.' '.TerminalText::sanitize($label).(null === $detail ? '' : '('.self::oneLine($detail).')');

        if (null === $summary) {
            return $head.self::liveOutput($output);
        }

        $result = TerminalText::sanitize($summary).(null === $durationMs ? '' : ' · '.self::duration($durationMs));

        return $head."\n  ".(new Style())->withDim()->apply('└ '.$result);
    }

    public static function duration(float $ms): string
    {
        return $ms < 1000 ? \sprintf('%d ms', max(0, (int) round($ms))) : \sprintf('%.1f s', $ms / 1000);
    }

    /**
     * @param list<string> $lines
     */
    private static function liveOutput(array $lines): string
    {
        $dim = new Style();
        $text = '';
        foreach ($lines as $line) {
            $line = TerminalText::sanitize($line);
            if (mb_strlen($line) > self::MAX_OUTPUT_LINE_LENGTH) {
                $line = mb_substr($line, 0, self::MAX_OUTPUT_LINE_LENGTH - 1).'…';
            }
            $text .= "\n  ".$dim->withDim()->apply('│ '.$line);
        }

        return $text;
    }

    private static function oneLine(string $detail): string
    {
        $firstLine = trim(strtok($detail, "\n") ?: '');
        $multiline = str_contains(trim($detail), "\n");
        $text = TerminalText::sanitize($firstLine);

        if (mb_strlen($text) > self::MAX_DETAIL_LENGTH) {
            return mb_substr($text, 0, self::MAX_DETAIL_LENGTH - 1).'…';
        }

        return $multiline ? $text.' …' : $text;
    }

    private static function color(string $color, string $text): string
    {
        return (new Style())->withColor($color)->apply($text);
    }
}
