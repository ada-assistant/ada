<?php

declare(strict_types=1);

namespace Ada\Cli\Agent;

use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;

/**
 * The playbooks a project keeps for its agents: `.agents/skills/<name>/SKILL.md` (and `.claude/skills/`,
 * where another agent's users already have theirs). Only the name and the description of each go in
 * the starting context; the body is read on demand with `fs_read`, like any file of the workspace. A
 * skill is know-how, never a capability: it unlocks no tool, and its files are a cloned repository's,
 * read through PathGuard.
 */
final class ProjectSkills
{
    public const int MAX_SKILLS = 30;
    public const int MAX_DESCRIPTION_LENGTH = 300;

    // the starting context has a ceiling server-side, and the instruction files come first
    public const int MAX_SECTION_LENGTH = 5_000;

    private const array DIRECTORIES = ['.agents/skills', '.claude/skills'];
    private const int MAX_FRONT_MATTER_BYTES = 4_096;

    /**
     * @return list<array{name: string, description: string, path: string}>
     */
    public static function find(PathGuard $pathGuard): array
    {
        $skills = [];
        foreach (self::DIRECTORIES as $directory) {
            try {
                $resolved = $pathGuard->resolveOwn($directory);
            } catch (PathRefusedException) {
                continue;
            }

            if (!is_dir($resolved)) {
                continue;
            }

            $names = scandir($resolved) ?: [];
            sort($names);
            foreach ($names as $name) {
                if (\count($skills) >= self::MAX_SKILLS) {
                    break 2;
                }

                if (1 !== preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) || isset($skills[$name])) {
                    continue;
                }

                $path = $directory.'/'.$name.'/SKILL.md';
                $description = self::describe($pathGuard, $path);
                if (null !== $description) {
                    $skills[$name] = ['name' => $name, 'description' => $description, 'path' => $path];
                }
            }
        }

        return array_values($skills);
    }

    public static function section(PathGuard $pathGuard): ?string
    {
        $skills = self::find($pathGuard);
        if ([] === $skills) {
            return null;
        }

        $section = "## Project skills\n\nPlaybooks this project wrote for the tasks below. When one fits what is asked, read it with fs_read before starting, then follow it:";
        foreach ($skills as $i => $skill) {
            $line = \sprintf("\n- %s (%s): %s", $skill['name'], $skill['path'], $skill['description']);
            if (mb_strlen($section.$line) > self::MAX_SECTION_LENGTH - 100) {
                return $section.\sprintf("\n- and %d more, in the same folders", \count($skills) - $i);
            }

            $section .= $line;
        }

        return $section;
    }

    private static function describe(PathGuard $pathGuard, string $path): ?string
    {
        try {
            $resolved = $pathGuard->resolveOwn($path);
        } catch (PathRefusedException) {
            return null;
        }

        if (!is_file($resolved)) {
            return null;
        }

        $head = str_replace("\r\n", "\n", (string) @file_get_contents($resolved, length: self::MAX_FRONT_MATTER_BYTES));
        $description = '';
        if (str_starts_with($head, "---\n") && false !== ($end = strpos($head, "\n---", 3))) {
            foreach (explode("\n", substr($head, 4, max(0, $end - 4))) as $line) {
                if (1 === preg_match('/^description\s*:\s*(.*)$/', $line, $match)) {
                    $description = trim($match[1], " \t\"'");
                }
            }
        }

        // one line of plain text: it sits in a list the model reads as the project's own words
        $description = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $description));

        return '' === $description ? 'no description given' : mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);
    }
}
