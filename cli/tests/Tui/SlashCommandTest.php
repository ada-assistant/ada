<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Tui\SlashCommand;
use PHPUnit\Framework\TestCase;

final class SlashCommandTest extends TestCase
{
    public function testAPlainMessageIsNotACommand(): void
    {
        self::assertNull(SlashCommand::parse('hello there'));
    }

    public function testAMessageStartingWithASlashButNoTextIsNotSpecialCased(): void
    {
        self::assertSame(['name' => '', 'argument' => ''], SlashCommand::parse('/'));
    }

    public function testACommandWithNoArgument(): void
    {
        self::assertSame(['name' => 'model', 'argument' => ''], SlashCommand::parse('/model'));
    }

    public function testACommandWithAnArgument(): void
    {
        self::assertSame(['name' => 'login', 'argument' => 'https://ada.example.org'], SlashCommand::parse('/login https://ada.example.org'));
    }

    public function testArgumentWhitespaceIsTrimmed(): void
    {
        self::assertSame(['name' => 'login', 'argument' => 'https://ada.example.org'], SlashCommand::parse('/login   https://ada.example.org  '));
    }

    public function testAPlainMessageHasNoCompletionPrefix(): void
    {
        self::assertNull(SlashCommand::completionPrefix('hello there'));
    }

    public function testABareSlashHasAnEmptyCompletionPrefix(): void
    {
        self::assertSame('', SlashCommand::completionPrefix('/'));
    }

    public function testACommandNameInProgressIsItsOwnCompletionPrefix(): void
    {
        self::assertSame('lo', SlashCommand::completionPrefix('/lo'));
    }

    public function testACommandNameFollowedByASpaceHasNoCompletionPrefix(): void
    {
        self::assertNull(SlashCommand::completionPrefix('/login '));
    }

    public function testACommandWithItsArgumentAlreadyTypedHasNoCompletionPrefix(): void
    {
        self::assertNull(SlashCommand::completionPrefix('/login https://ada.example.org'));
    }
}
