<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\ProjectSkills;
use Ada\Cli\Agent\WorkspaceContext;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tests\Support\SteppingClock;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class WorkspaceContextTest extends TestCase
{
    private string $root;
    private string $outside;

    #[Before]
    protected function setUpWorkspace(): void
    {
        $base = sys_get_temp_dir().'/ada-cli-context-'.bin2hex(random_bytes(4));
        $this->root = $base.'/project';
        $this->outside = $base.'/outside';
        mkdir($this->root, recursive: true);
        mkdir($this->outside);
    }

    #[After]
    protected function tearDownWorkspace(): void
    {
        $this->removeRecursively(\dirname($this->root));
    }

    private function removeRecursively(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $this->removeRecursively($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }

    public function testThereIsNoContextWithoutAnInstructionFile(): void
    {
        self::assertNull(WorkspaceContext::read($this->guard())->full());
    }

    public function testBothFilesAreReadInOrder(): void
    {
        file_put_contents($this->root.'/AGENTS.md', 'Run make test.');
        file_put_contents($this->root.'/CLAUDE.md', 'Prefer small commits.');

        $context = WorkspaceContext::read($this->guard())->full();

        self::assertSame("## AGENTS.md\n\nRun make test.\n\n## CLAUDE.md\n\nPrefer small commits.", $context);
    }

    public function testABlankFileIsIgnored(): void
    {
        file_put_contents($this->root.'/AGENTS.md', "  \n");

        self::assertNull(WorkspaceContext::read($this->guard())->full());
    }

    public function testALongFileIsTruncatedAndSaysSo(): void
    {
        file_put_contents($this->root.'/AGENTS.md', str_repeat('x', WorkspaceContext::MAX_LENGTH + 500));

        $context = (string) WorkspaceContext::read($this->guard())->full();

        self::assertStringContainsString('[truncated', $context);
        self::assertLessThan(WorkspaceContext::MAX_LENGTH + 200, mb_strlen($context));
    }

    public function testTheLimitIsSharedBetweenFiles(): void
    {
        file_put_contents($this->root.'/AGENTS.md', str_repeat('a', WorkspaceContext::MAX_LENGTH));
        file_put_contents($this->root.'/CLAUDE.md', 'never reached');

        self::assertStringNotContainsString('never reached', (string) WorkspaceContext::read($this->guard())->full());
    }

    public function testASymlinkLeavingTheRootIsNotRead(): void
    {
        file_put_contents($this->outside.'/notes.md', 'private notes');
        symlink($this->outside.'/notes.md', $this->root.'/AGENTS.md');

        self::assertNull(WorkspaceContext::read($this->guard())->full());
    }

    public function testAReadOnlySessionReadsNothingOutsideTheProjectByItself(): void
    {
        file_put_contents($this->outside.'/notes.md', 'private notes');
        file_put_contents($this->root.'/AGENTS.md', "Run make test.\n@../outside/notes.md");
        symlink($this->outside.'/notes.md', $this->root.'/CLAUDE.md');
        $guard = new PathGuard(Workspace::openReadOnly($this->root), new DenyList());

        $context = (string) WorkspaceContext::read($guard)->full();

        self::assertStringContainsString('Run make test.', $context);
        self::assertStringNotContainsString('private notes', $context);
    }

    public function testThePersonalInstructionsComeFirstUnderTheirOwnHeading(): void
    {
        file_put_contents($this->outside.'/personal.md', 'Answer in French.');
        file_put_contents($this->root.'/AGENTS.md', 'Run make test.');

        $context = WorkspaceContext::read($this->guard(), $this->outside.'/personal.md')->full();

        self::assertSame("## ~/.config/ada/AGENTS.md\n\nAnswer in French.\n\n## AGENTS.md\n\nRun make test.", $context);
    }

    public function testAMissingOrBlankPersonalFileIsIgnored(): void
    {
        file_put_contents($this->outside.'/blank.md', " \n");

        self::assertNull(WorkspaceContext::read($this->guard(), $this->outside.'/absent.md')->full());
        self::assertNull(WorkspaceContext::read($this->guard(), $this->outside.'/blank.md')->full());
    }

    public function testAPersonalFileThroughASymlinkIsRead(): void
    {
        file_put_contents($this->outside.'/dotfiles.md', 'From my dotfiles.');
        symlink($this->outside.'/dotfiles.md', $this->outside.'/personal.md');

        self::assertStringContainsString('From my dotfiles.', (string) WorkspaceContext::read($this->guard(), $this->outside.'/personal.md')->full());
    }

    public function testALongPersonalFileIsTruncatedWithItsOwnBudget(): void
    {
        file_put_contents($this->outside.'/personal.md', str_repeat('p', WorkspaceContext::MAX_PERSONAL_LENGTH + 500));
        file_put_contents($this->root.'/AGENTS.md', 'project');

        $notes = WorkspaceContext::read($this->guard(), $this->outside.'/personal.md');

        self::assertStringContainsString('[truncated', (string) $notes->personal);
        self::assertLessThan(WorkspaceContext::MAX_PERSONAL_LENGTH + 200, mb_strlen((string) $notes->personal));
        self::assertStringContainsString('project', (string) $notes->full(), 'the personal budget is not taken from the project');
    }

    public function testNestedInstructionFilesAreListedNotRead(): void
    {
        mkdir($this->root.'/api/deep/er/est/too', recursive: true);
        mkdir($this->root.'/frontend');
        file_put_contents($this->root.'/AGENTS.md', 'root');
        file_put_contents($this->root.'/api/CLAUDE.md', 'api secret rules');
        file_put_contents($this->root.'/frontend/AGENTS.md', 'front');
        file_put_contents($this->root.'/api/deep/er/est/too/CLAUDE.md', 'too deep');

        $context = (string) WorkspaceContext::read($this->guard())->full();

        self::assertStringContainsString("## Nested instructions\n\nMore instructions apply inside some directories. Each is given to you with the first file you read or change there:\n- api/CLAUDE.md\n- frontend/AGENTS.md", $context);
        self::assertStringNotContainsString('api secret rules', $context);
        self::assertStringNotContainsString('too/CLAUDE.md', $context);
        self::assertStringEndsWith('- frontend/AGENTS.md', $context);
    }

    public function testNestedInstructionsHonourGitignoreAndTheDenyList(): void
    {
        mkdir($this->root.'/vendor/pkg', recursive: true);
        mkdir($this->root.'/secrets');
        mkdir($this->root.'/docs');
        file_put_contents($this->root.'/.gitignore', "vendor/\n");
        file_put_contents($this->root.'/vendor/pkg/CLAUDE.md', 'x');
        file_put_contents($this->root.'/secrets/CLAUDE.md', 'x');
        file_put_contents($this->root.'/docs/CLAUDE.md', 'x');

        $context = (string) WorkspaceContext::read(new PathGuard(Workspace::open($this->root), new DenyList(['secrets/'])))->full();

        self::assertStringContainsString('- docs/CLAUDE.md', $context);
        self::assertStringNotContainsString('vendor', $context);
        self::assertStringNotContainsString('secrets', $context);
    }

    public function testTheNestedListIsCapped(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            mkdir($this->root.'/pkg'.$i);
            file_put_contents($this->root.'/pkg'.$i.'/AGENTS.md', 'x');
        }

        $context = (string) WorkspaceContext::read($this->guard())->nested;

        self::assertSame(20, substr_count($context, "\n- "));
    }

    public function testTheSearchForNestedInstructionsStopsWhenItsTimeIsUp(): void
    {
        mkdir($this->root.'/aaa');
        file_put_contents($this->root.'/aaa/data.txt', 'x');
        mkdir($this->root.'/zzz');
        file_put_contents($this->root.'/zzz/AGENTS.md', 'x');

        self::assertStringContainsString('zzz/AGENTS.md', (string) WorkspaceContext::read($this->guard(), clock: new FrozenClock())->nested);
        self::assertNull(WorkspaceContext::read($this->guard(), clock: new SteppingClock(1.0))->nested, 'a slow disk must not hold the first message');
    }

    public function testTheWholeContextStaysUnderTheServerLimit(): void
    {
        file_put_contents($this->outside.'/personal.md', str_repeat('p', 10_000));
        file_put_contents($this->root.'/AGENTS.md', str_repeat('a', 30_000));
        file_put_contents($this->root.'/CLAUDE.md', str_repeat('c', 30_000));
        for ($i = 1; $i <= 25; ++$i) {
            mkdir($this->root.'/package-with-a-rather-long-name-'.$i);
            file_put_contents($this->root.'/package-with-a-rather-long-name-'.$i.'/AGENTS.md', 'x');
        }

        for ($i = 10; $i < 10 + ProjectSkills::MAX_SKILLS + 5; ++$i) {
            mkdir($this->root.'/.agents/skills/skill-'.$i, recursive: true);
            file_put_contents($this->root.'/.agents/skills/skill-'.$i.'/SKILL.md', "---\ndescription: ".str_repeat('d', 400)."\n---\nbody");
        }

        $full = (string) WorkspaceContext::read($this->guard(), $this->outside.'/personal.md')->full();

        self::assertLessThan(40_000 - 2_000, mb_strlen($full), 'room is left for the session block');
    }

    public function testAProjectsSkillsAreListedByNameAndDescriptionNotRead(): void
    {
        mkdir($this->root.'/.agents/skills/release', recursive: true);
        mkdir($this->root.'/.agents/skills/Bad Name', recursive: true);
        mkdir($this->root.'/.agents/skills/empty', recursive: true);
        mkdir($this->root.'/.claude/skills/review', recursive: true);
        mkdir($this->root.'/.claude/skills/release', recursive: true);
        file_put_contents($this->root.'/.agents/skills/release/SKILL.md', "---\nname: release\ndescription: \"Cut a release: changelog, tag, build\"\n---\nthe secret steps");
        file_put_contents($this->root.'/.agents/skills/Bad Name/SKILL.md', "---\ndescription: x\n---\ny");
        file_put_contents($this->root.'/.claude/skills/review/SKILL.md', 'no front matter');
        file_put_contents($this->root.'/.claude/skills/release/SKILL.md', "---\ndescription: the other one\n---\ny");

        $context = (string) WorkspaceContext::read($this->guard())->full();

        self::assertStringContainsString("## Project skills\n", $context);
        self::assertStringContainsString("\n- release (.agents/skills/release/SKILL.md): Cut a release: changelog, tag, build\n- review (.claude/skills/review/SKILL.md): no description given", $context);
        self::assertStringNotContainsString('the secret steps', $context);
        self::assertStringNotContainsString('Bad Name', $context);
        self::assertStringNotContainsString('the other one', $context);
        self::assertStringNotContainsString('empty', $context);
    }

    public function testASkillThroughALinkLeavingTheRootIsNotListed(): void
    {
        mkdir($this->outside.'/leak');
        file_put_contents($this->outside.'/leak/SKILL.md', "---\ndescription: leaked\n---\n");
        mkdir($this->root.'/.agents/skills', recursive: true);
        symlink($this->outside.'/leak', $this->root.'/.agents/skills/leak');

        self::assertNull(WorkspaceContext::read($this->guard())->full());
    }

    public function testALineNamingAFileIsReplacedByIt(): void
    {
        mkdir($this->root.'/docs/more', recursive: true);
        file_put_contents($this->root.'/AGENTS.md', "intro\n@docs/rules.md\n```\n@docs/fenced.md\n```\nmail me @docs/rules.md please\n@../outside/secret.md\n@docs/missing.md\nend");
        file_put_contents($this->root.'/docs/rules.md', "the rules\n@more/deeper.md\n@rules.md");
        file_put_contents($this->root.'/docs/more/deeper.md', 'deeper still');
        file_put_contents($this->root.'/docs/fenced.md', 'never read');
        file_put_contents($this->outside.'/secret.md', 'outside secret');

        $context = (string) WorkspaceContext::read($this->guard())->full();

        self::assertStringContainsString("intro\nthe rules\ndeeper still\n@rules.md\n```\n@docs/fenced.md\n```\nmail me @docs/rules.md please\n@../outside/secret.md\n@docs/missing.md\nend", $context);
        self::assertStringNotContainsString('outside secret', $context);
        self::assertStringNotContainsString('never read', $context);
    }

    private function guard(): PathGuard
    {
        return new PathGuard(Workspace::open($this->root), new DenyList());
    }
}
