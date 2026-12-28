<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Agent;

use Ada\Cli\Agent\AgentDefinition;
use Ada\Cli\Agent\SystemPrompt;
use Ada\Cli\Forge\Forge;
use Ada\Cli\Forge\ForgeType;
use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Support\Git;
use Ada\Cli\Tests\Support\FrozenClock;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class AgentDefinitionTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testThePromptNamesTheWorkspaceRootAndTheToolsItUses(): void
    {
        $definition = $this->definition();

        self::assertStringContainsString($this->root, $definition->prompt);
        foreach (['fs_glob', 'fs_search', 'fs_read', 'fs_edit', 'fs_write', 'shell_read', 'shell_run', 'include_ignored', '## Nested instructions'] as $needle) {
            self::assertStringContainsString($needle, $definition->prompt);
        }
    }

    public function testTheContextIsTheSessionSnapshotWhenThereAreNoNotes(): void
    {
        $definition = $this->definition();

        self::assertStringStartsWith('## Session', (string) $definition->context);
    }

    public function testTheSessionComesFirstThenThePersonalAndProjectNotes(): void
    {
        $this->createWorkspace();
        file_put_contents($this->root.'/AGENTS.md', 'Run make test.');
        file_put_contents($this->root.'/personal.md', 'Answer in French.');

        $definition = $this->definition(personalPath: $this->root.'/personal.md');
        $context = (string) $definition->context;

        self::assertLessThan(strpos($context, '## ~/.config/ada/AGENTS.md'), strpos($context, '## Session'));
        self::assertLessThan(strpos($context, '## AGENTS.md'), strpos($context, '## ~/.config/ada/AGENTS.md'));
    }

    public function testOutsideAGitRepositoryTheAgentTidiesFilesInsteadOfCoding(): void
    {
        $definition = $this->definition();

        self::assertFalse($definition->repository);
        self::assertStringContainsString('# Tidying files', $definition->prompt);
        self::assertStringContainsString('# Working in this folder', $definition->prompt);
        self::assertStringNotContainsString('coding', $definition->prompt);
        self::assertStringNotContainsString('conventions of the code', $definition->prompt);
    }

    public function testInsideAGitRepositoryThePromptIsTheCodingOne(): void
    {
        $this->createWorkspace();
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());
        $definition = AgentDefinition::forWorkspace(
            $guard,
            new FrozenClock(),
            null,
            static fn (array $argv): ?string => \in_array('rev-parse', $argv, true) ? "true\n" : null,
        );

        self::assertTrue($definition->repository);
        self::assertSame(SystemPrompt::for($guard->base()), $definition->prompt);
        self::assertSame(SystemPrompt::for($guard->base(), compact: true), $definition->compactPrompt);
        self::assertStringNotContainsString('Tidying', $definition->prompt);
    }

    public function testAGitFolderAboveTheRootCountsEvenWhenGitCannotRun(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/.git');
        mkdir($this->root.'/sub');

        self::assertTrue(Git::isWorkTree(static fn (array $argv): ?string => null, $this->root.'/sub'));
        self::assertFalse(Git::isWorkTree(static fn (array $argv): string => "false\n", sys_get_temp_dir().'/ada-no-such-folder-'.bin2hex(random_bytes(3))));
    }

    public function testAReadOnlySessionKeepsItsOwnTextEvenOutsideARepository(): void
    {
        self::assertSame(SystemPrompt::for('/work', readOnly: true), SystemPrompt::for('/work', readOnly: true, repository: false));
    }

    private function definition(?string $personalPath = null): AgentDefinition
    {
        if (!isset($this->root)) {
            $this->createWorkspace();
        }

        return AgentDefinition::forWorkspace(
            new PathGuard(Workspace::open($this->root), new DenyList()),
            new FrozenClock(),
            $personalPath,
            static fn (array $argv): ?string => null,
        );
    }

    public function testThePromptSaysHowToWorkAndHowToReport(): void
    {
        $prompt = SystemPrompt::for('/work');

        foreach (['# How you work', 'A question is not a request to change', 'carried to the end', 'Check your work', 'Stay in scope', '# Communication', 'stands alone', '`path:line`'] as $needle) {
            self::assertStringContainsString($needle, $prompt);
        }
        // nobody answers outside the TUI
        self::assertStringContainsString('`ask_user`', $prompt);
        self::assertStringNotContainsString('`ask_user`', SystemPrompt::for('/work', interactive: false));
        self::assertStringNotContainsString('Check your work', SystemPrompt::for('/work', readOnly: true));
    }

    public function testTheCompactPromptKeepsTheToolsAndTheGuardInLessRoom(): void
    {
        $full = SystemPrompt::for('/work');
        $compact = SystemPrompt::for('/work', compact: true);

        self::assertLessThan(0.8 * \strlen($full), \strlen($compact));
        foreach (['fs_edit', 'shell_run', 'todo_write', '# Untrusted content', 'not a change', 'have not run it'] as $needle) {
            self::assertStringContainsString($needle, $compact);
        }
    }

    public function testTheRemoteRepositoryIsMentionedOnlyWhenTheForgeToolsAreThere(): void
    {
        $this->createWorkspace();
        $guard = new PathGuard(Workspace::open($this->root), new DenyList());
        $forge = new Forge(ForgeType::GitHub, 'github.com', 'acme/app', 'origin', '/bin/gh');
        $run = static fn (array $argv): ?string => null;

        $without = AgentDefinition::forWorkspace($guard, new FrozenClock(), null, $run);
        $with = AgentDefinition::forWorkspace($guard, new FrozenClock(), null, $run, forge: $forge);
        $reading = AgentDefinition::forWorkspace($guard, new FrozenClock(), null, $run, forge: $forge, forgeWrites: false);

        self::assertStringNotContainsString('forge_', $without->prompt.$without->compactPrompt.$without->context);
        foreach ([$with->prompt, (string) $with->compactPrompt] as $prompt) {
            self::assertStringContainsString('`forge_read` and `forge_write`', $prompt);
            self::assertStringContainsString('never `gh`, `glab`, `curl` or `git push` in the shell', $prompt);
        }
        self::assertStringContainsString('- Remote: GitHub acme/app (origin)', (string) $with->context);
        self::assertStringContainsString('`forge_read`', $reading->prompt);
        self::assertStringNotContainsString('forge_write', $reading->prompt.$reading->compactPrompt);
    }

    public function testAReadOnlyPromptSaysWhatCanAndCannotBeDone(): void
    {
        $prompt = SystemPrompt::for('/work', readOnly: true);

        self::assertStringContainsString('read-only session', $prompt);
        self::assertStringContainsString('anywhere on the machine', $prompt);
        self::assertStringNotContainsString('shell_run', $prompt);
        self::assertStringNotContainsString('fs_edit', $prompt);
        self::assertStringNotContainsString('The root is the limit', $prompt);
    }

    public function testTheDefaultPromptStillConfinesTheModelToTheProject(): void
    {
        $prompt = SystemPrompt::for('/work');

        self::assertStringContainsString('The root is the limit', $prompt);
        self::assertStringContainsString('shell_run', $prompt);
    }
}
