<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Tool\AtomicFileWriter;
use Ada\Cli\Tool\ToolCallException;

/**
 * `/remember`: one line the user wants every later conversation of this project to start from, added
 * under a "Notes" heading of the project's instruction file. The terminal has no long-term memory by
 * design; the file is the project's, versioned and read by other agents too.
 */
final class ProjectMemory
{
    public const int MAX_NOTE_LENGTH = 500;
    private const string HEADING = '## Notes';

    /**
     * @return string the file the note went to, relative to the working directory
     *
     * @throws ToolCallException|\Ada\Cli\Policy\PathRefusedException
     */
    public static function remember(PathGuard $pathGuard, string $note): string
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if ('' === $note) {
            throw ToolCallException::because('Nothing to remember: write the note after the command.');
        }

        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw ToolCallException::because(\sprintf('A note holds %d characters at most; put anything longer in the file yourself.', self::MAX_NOTE_LENGTH));
        }

        $name = WorkspaceContext::FILES[0];
        foreach (WorkspaceContext::FILES as $candidate) {
            if (is_file($pathGuard->resolve($candidate))) {
                $name = $candidate;
                break;
            }
        }

        $resolved = $pathGuard->resolve($name);
        if (is_link($resolved)) {
            throw ToolCallException::because(\sprintf('"%s" is a symlink: the note was not written.', $name));
        }

        $exists = is_file($resolved);
        $content = $exists ? str_replace("\r\n", "\n", (string) file_get_contents($resolved)) : '';
        AtomicFileWriter::write($resolved, self::with($content, '- '.$note), $name, $exists ? fileperms($resolved) & 0777 : null);

        return $name;
    }

    private static function with(string $content, string $line): string
    {
        $lines = '' === trim($content) ? [] : explode("\n", rtrim($content, "\n"));
        $heading = array_search(self::HEADING, array_map(rtrim(...), $lines), true);
        if (false === $heading) {
            return implode("\n", [...$lines, ...([] === $lines ? [] : ['']), self::HEADING, '', $line])."\n";
        }

        // the end of the section: the next heading of the same level or above, else the end of the file
        $end = \count($lines);
        for ($i = $heading + 1; $i < \count($lines); ++$i) {
            if (1 === preg_match('/^#{1,2} /', $lines[$i])) {
                $end = $i;
                break;
            }
        }

        $last = $end;
        while ($last > $heading + 1 && '' === trim($lines[$last - 1])) {
            --$last;
        }

        $tail = \array_slice($lines, $end);
        $before = \array_slice($lines, 0, $last);
        if ($last === $heading + 1) {
            $before[] = '';
        }

        return implode("\n", [...$before, $line, ...([] === $tail ? [] : ['', ...$tail])])."\n";
    }
}
