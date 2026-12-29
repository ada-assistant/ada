<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\SlashCommandName;
use PHPUnit\Framework\TestCase;

final class SlashCommandNameTest extends TestCase
{
    public function testMatchingFiltersByPrefixInDeclarationOrder(): void
    {
        self::assertSame([SlashCommandName::Login, SlashCommandName::Logout], SlashCommandName::matching('lo'));
    }

    public function testMatchingAnEmptyPrefixReturnsEveryCommand(): void
    {
        self::assertSame(SlashCommandName::cases(), SlashCommandName::matching(''));
    }

    public function testMatchingIsCaseInsensitive(): void
    {
        self::assertSame([SlashCommandName::Model], SlashCommandName::matching('MOD'));
    }

    public function testMatchingWithNoCandidateReturnsAnEmptyList(): void
    {
        self::assertSame([], SlashCommandName::matching('zz'));
    }

    public function testEveryCommandHasADescription(): void
    {
        foreach (SlashCommandName::cases() as $command) {
            self::assertNotSame('', $command->description());
        }
    }

    public function testOnlyAFewCommandsTakeAnArgument(): void
    {
        $hints = [];
        foreach (SlashCommandName::cases() as $command) {
            if (null !== $command->argumentHint()) {
                $hints[$command->value] = $command->argumentHint();
            }
        }

        self::assertSame(['model' => 'tier', 'login' => 'server', 'hooks' => 'approve|revoke', 'mcp' => 'approve|revoke|restart <name>', 'attach' => 'path|clear', 'diff' => 'ada|--staged', 'remember' => 'note', 'resume' => 'uuid'], $hints);
    }

    public function testTheHelpShowsTheArgumentHint(): void
    {
        $markdown = SlashCommandName::helpMarkdown();

        self::assertStringContainsString('`/login [server]`', $markdown);
        self::assertStringContainsString('`/resume [uuid]`', $markdown);
        self::assertStringContainsString('`/new`', $markdown);
    }

    public function testHelpMarkdownListsEveryCommand(): void
    {
        $markdown = SlashCommandName::helpMarkdown();

        foreach (SlashCommandName::cases() as $command) {
            self::assertStringContainsString('`/'.$command->value, $markdown);
        }
    }
}
