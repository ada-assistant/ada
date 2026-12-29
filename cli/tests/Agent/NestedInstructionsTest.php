<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\NestedInstructions;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class NestedInstructionsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheInstructionsOfAFolderComeWithTheFirstCallThatTouchesItAndOnlyOnce(): void
    {
        $instructions = $this->instructions();
        mkdir($this->root.'/api/src', recursive: true);
        file_put_contents($this->root.'/AGENTS.md', 'root rules');
        file_put_contents($this->root.'/api/AGENTS.md', 'api rules');
        file_put_contents($this->root.'/api/src/CLAUDE.md', 'src rules');
        file_put_contents($this->root.'/api/src/a.php', '<?php');
        file_put_contents($this->root.'/top.php', '<?php');

        self::assertNull($instructions->for('c1', ['path' => 'top.php']));
        self::assertNull($instructions->for('c1', ['command' => 'ls']));

        $first = (string) $instructions->for('c1', ['path' => 'api/src/a.php']);
        self::assertStringNotContainsString('root rules', $first);
        self::assertStringContainsString('everything under api/ (from api/AGENTS.md)', $first);
        self::assertLessThan(strpos($first, 'src rules'), strpos($first, 'api rules'));

        self::assertNull($instructions->for('c1', ['path' => 'api/src/a.php']));
        self::assertNull($instructions->for('c1', ['path' => 'api']));
        self::assertStringContainsString('api rules', (string) $instructions->for('c2', ['path' => 'api']));

        $instructions->forget('c1');
        self::assertStringContainsString('api rules', (string) $instructions->for('c1', ['files' => [['path' => 'api/new.php']]]));
    }

    public function testAnInstructionFileIsNotAddedToItsOwnReadingNorReadThroughALinkOrADeniedName(): void
    {
        $instructions = $this->instructions();
        $outside = \dirname($this->root).'/ada-nested-outside-'.bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside.'/AGENTS.md', 'outside rules');
        mkdir($this->root.'/pkg');
        mkdir($this->root.'/linked');
        file_put_contents($this->root.'/pkg/AGENTS.md', "pkg rules\n@notes.md");
        file_put_contents($this->root.'/pkg/notes.md', 'imported notes');
        symlink($outside.'/AGENTS.md', $this->root.'/linked/AGENTS.md');
        file_put_contents($this->root.'/linked/a.txt', 'a');

        try {
            self::assertNull($instructions->for('c1', ['path' => 'pkg/AGENTS.md']));
            self::assertNull($instructions->for('c1', ['path' => 'linked/a.txt']));
            self::assertNull($instructions->for('c1', ['path' => '../elsewhere']));
            self::assertStringContainsString("pkg rules\nimported notes", (string) $instructions->for('c1', ['path' => 'pkg/notes.md']));
        } finally {
            unlink($outside.'/AGENTS.md');
            rmdir($outside);
        }
    }

    public function testAReadOnlySessionFollowsNoLinkOutOfTheProject(): void
    {
        $this->createWorkspace();
        $outside = \dirname($this->root).'/ada-nested-outside-'.bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside.'/AGENTS.md', 'outside rules');
        mkdir($this->root.'/linked');
        symlink($outside.'/AGENTS.md', $this->root.'/linked/AGENTS.md');
        file_put_contents($this->root.'/linked/a.txt', 'a');
        $instructions = new NestedInstructions(new PathGuard(Workspace::openReadOnly($this->root), new DenyList()));

        try {
            self::assertNull($instructions->for('c1', ['path' => 'linked/a.txt']));
        } finally {
            unlink($outside.'/AGENTS.md');
            rmdir($outside);
        }
    }

    public function testALongFileIsCut(): void
    {
        $instructions = $this->instructions();
        mkdir($this->root.'/pkg');
        file_put_contents($this->root.'/pkg/AGENTS.md', str_repeat('a', NestedInstructions::MAX_LENGTH + 500));

        $note = (string) $instructions->for('c1', ['path' => 'pkg/x']);

        self::assertStringEndsWith('[truncated: read the file for the rest]', $note);
        self::assertLessThan(NestedInstructions::MAX_LENGTH + 300, mb_strlen($note));
    }

    private function instructions(): NestedInstructions
    {
        $this->createWorkspace();
        $this->root = (string) realpath($this->root);

        return new NestedInstructions(new PathGuard(Workspace::open($this->root), new DenyList()));
    }
}
