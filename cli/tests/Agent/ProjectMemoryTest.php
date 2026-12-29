<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\ProjectMemory;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\ToolCallException;
use PHPUnit\Framework\TestCase;

final class ProjectMemoryTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheFirstNoteCreatesTheFileAndTheNextOnesFollowIt(): void
    {
        $guard = $this->guard();

        self::assertSame('AGENTS.md', ProjectMemory::remember($guard, "  run the tests with\n make test  "));
        ProjectMemory::remember($guard, 'never push to main');

        self::assertSame("## Notes\n\n- run the tests with make test\n- never push to main\n", file_get_contents($this->root.'/AGENTS.md'));
    }

    public function testANoteJoinsTheNotesOfTheFileThatExistsWhereverTheSectionIs(): void
    {
        $guard = $this->guard();
        file_put_contents($this->root.'/CLAUDE.md', "# Project\n\nintro\n\n## Notes\n\n- first\n\n### detail\n\nkept\n\n## Other\n\nend\n");

        self::assertSame('CLAUDE.md', ProjectMemory::remember($guard, 'second'));

        self::assertSame("# Project\n\nintro\n\n## Notes\n\n- first\n\n### detail\n\nkept\n- second\n\n## Other\n\nend\n", file_get_contents($this->root.'/CLAUDE.md'));
        self::assertFileDoesNotExist($this->root.'/AGENTS.md');
    }

    public function testAFileWithoutTheSectionGetsItAtItsEnd(): void
    {
        $guard = $this->guard();
        file_put_contents($this->root.'/AGENTS.md', "# Project\r\n\r\nrules");
        chmod($this->root.'/AGENTS.md', 0640);

        ProjectMemory::remember($guard, 'a note');

        clearstatcache();
        self::assertSame("# Project\n\nrules\n\n## Notes\n\n- a note\n", file_get_contents($this->root.'/AGENTS.md'));
        self::assertSame(0640, fileperms($this->root.'/AGENTS.md') & 0777);
    }

    public function testAnEmptyOrEndlessNoteIsRefused(): void
    {
        $guard = $this->guard();

        foreach (['   ', str_repeat('a', ProjectMemory::MAX_NOTE_LENGTH + 1)] as $note) {
            try {
                ProjectMemory::remember($guard, $note);
                self::fail('Expected a refusal.');
            } catch (ToolCallException) {
            }
        }

        self::assertFileDoesNotExist($this->root.'/AGENTS.md');
    }

    private function guard(): PathGuard
    {
        $this->createWorkspace();
        $this->root = (string) realpath($this->root);

        return new PathGuard(Workspace::open($this->root), new DenyList());
    }
}
