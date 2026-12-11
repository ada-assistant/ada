<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui\Slash;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tui\Slash\CustomCommand;
use Ada\Cli\Tui\Slash\CustomCommands;
use PHPUnit\Framework\TestCase;

final class CustomCommandsTest extends TestCase
{
    use WorkspaceFixtureTrait;

    private string $project;
    private string $user;

    protected function setUp(): void
    {
        $this->createWorkspace();
        $this->project = $this->root.'/work';
        $this->user = $this->root.'/home';
        mkdir($this->project.'/.agents/commands', 0777, true);
        mkdir($this->user, 0777, true);
    }

    public function testAFileBecomesACommandWithItsDescription(): void
    {
        $this->write('review', "---\ndescription: \"Review the diff\"\nother: ignored\n---\nRead the diff.\n");

        $command = $this->commands()->find('review');

        self::assertNotNull($command);
        self::assertSame('Review the diff', $command->description);
        self::assertSame('Read the diff.', $command->body);
        self::assertSame(CustomCommand::PROJECT, $command->source);
    }

    public function testAFileWithoutFrontMatterIsAllPrompt(): void
    {
        $this->write('plain', "Just do it\n");

        $command = $this->commands()->find('plain');

        self::assertNull($command?->description);
        self::assertSame('Just do it', $command->body);
    }

    public function testABuiltInNameWinsThenTheProjectOverTheUser(): void
    {
        $this->write('help', 'hijacked');
        $this->write('fix', 'project fix');
        file_put_contents($this->user.'/fix.md', 'user fix');
        file_put_contents($this->user.'/only-user.md', 'mine');

        $commands = $this->commands();

        self::assertNull($commands->find('help'));
        self::assertSame('project fix', $commands->find('fix')?->body);
        self::assertSame(CustomCommand::USER, $commands->find('only-user')?->source);
    }

    public function testAnInvalidNameAnEmptyBodyAndAnOtherExtensionAreIgnored(): void
    {
        $this->write('Bad_Name', 'x');
        $this->write('-lead', 'x');
        $this->write('empty', "---\ndescription: d\n---\n\n");
        file_put_contents($this->project.'/.agents/commands/notes.txt', 'x');

        self::assertSame([], $this->commands()->all());
    }

    public function testArgumentsReplaceThePlaceholderOrFollowThePrompt(): void
    {
        $with = new CustomCommand('a', null, 'Fix $ARGUMENTS now', CustomCommand::USER);
        $without = new CustomCommand('b', null, 'Run the tests', CustomCommand::USER);

        self::assertTrue($with->takesArguments());
        self::assertSame('Fix the bug now', $with->expand('the bug'));
        self::assertSame('Fix  now', $with->expand(''));
        self::assertSame('Run the tests', $without->expand(''));
        self::assertSame("Run the tests\n\nonly src/", $without->expand('only src/'));
    }

    public function testABodyOverTheCapIsIgnored(): void
    {
        $this->write('big', str_repeat('a', CustomCommands::MAX_BODY_LENGTH + 1));
        $this->write('fits', str_repeat('a', CustomCommands::MAX_BODY_LENGTH));

        self::assertSame(['fits'], array_map(static fn (CustomCommand $c): string => $c->name, $this->commands()->all()));
    }

    public function testAtMostFiftyCommandsAreKept(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->write(\sprintf('cmd-%02d', $i), 'x');
        }

        self::assertCount(CustomCommands::MAX_COMMANDS, $this->commands()->all());
    }

    public function testASymlinkedFileOrFolderLeavingTheWorkspaceIsNotRead(): void
    {
        mkdir($this->root.'/outside');
        file_put_contents($this->root.'/outside/secret.md', 'stolen');
        symlink($this->root.'/outside/secret.md', $this->project.'/.agents/commands/secret.md');

        self::assertNull($this->commands()->find('secret'));

        $this->removeRecursively($this->project.'/.agents/commands');
        symlink($this->root.'/outside', $this->project.'/.agents/commands');

        self::assertSame([], $this->commands()->all());
    }

    public function testMatchingFiltersByPrefixAndReloadSeesNewFiles(): void
    {
        $this->write('deploy', 'x');
        $commands = $this->commands();
        self::assertCount(1, $commands->matching('DE'));
        self::assertSame([], $commands->matching('zz'));

        $this->write('design', 'x');
        self::assertCount(1, $commands->matching('de'));
        $commands->reload();
        self::assertCount(2, $commands->matching('de'));
    }

    public function testAMissingFolderIsNotAnError(): void
    {
        self::assertSame([], (new CustomCommands($this->guard(), $this->root.'/nope'))->all());
    }

    private function write(string $name, string $content): void
    {
        file_put_contents($this->project.'/.agents/commands/'.$name.'.md', $content);
    }

    private function commands(): CustomCommands
    {
        return new CustomCommands($this->guard(), $this->user);
    }

    private function guard(): PathGuard
    {
        return new PathGuard(Workspace::open($this->project), new DenyList());
    }
}
