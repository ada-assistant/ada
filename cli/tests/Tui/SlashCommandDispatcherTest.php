<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Tui;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Tui\Slash\CustomCommand;
use Ada\Cli\Tui\Slash\CustomCommands;
use Ada\Cli\Tui\Slash\SlashCommandDispatcher;
use Ada\Cli\Tui\SlashCommandName;
use PHPUnit\Framework\TestCase;

final class SlashCommandDispatcherTest extends TestCase
{
    /** @var list<string> */
    private array $unknown = [];

    public function testDispatchesToTheRegisteredHandlerWithTheTrimmedArgument(): void
    {
        $received = null;
        $dispatcher = $this->dispatcher()->register(SlashCommandName::Login, static function (string $argument) use (&$received): void {
            $received = $argument;
        });

        self::assertTrue($dispatcher->dispatch('/login   https://ada.example.test '));
        self::assertSame('https://ada.example.test', $received);
    }

    public function testALineThatIsNotACommandIsLeftAlone(): void
    {
        self::assertFalse($this->dispatcher()->dispatch('hello /login'));
        self::assertSame([], $this->unknown);
    }

    public function testAnUnknownCommandIsReportedButHandled(): void
    {
        self::assertTrue($this->dispatcher()->dispatch('/nope now'));
        self::assertSame(['nope'], $this->unknown);
    }

    public function testACustomCommandIsRunBeforeAnUnknownOneIsReported(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-dispatch-'.bin2hex(random_bytes(4));
        mkdir($dir.'/commands', 0777, true);
        file_put_contents($dir.'/commands/ship.md', 'Ship $ARGUMENTS');

        try {
            $received = null;
            $dispatcher = $this->dispatcher()->withCustomCommands(
                new CustomCommands(new PathGuard(Workspace::open($dir), new DenyList()), $dir.'/commands'),
                static function (CustomCommand $command, string $argument) use (&$received): void {
                    $received = [$command->name, $argument];
                },
            );

            self::assertTrue($dispatcher->dispatch('/ship  now '));
            self::assertSame(['ship', 'now'], $received);
            self::assertTrue($dispatcher->dispatch('/nope'));
            self::assertSame(['nope'], $this->unknown);
        } finally {
            @unlink($dir.'/commands/ship.md');
            @rmdir($dir.'/commands');
            @rmdir($dir);
        }
    }

    public function testEveryCommandHasAHandler(): void
    {
        $dispatcher = $this->dispatcher();
        foreach (SlashCommandName::cases() as $command) {
            $dispatcher->register($command, static function (): void {
            });
        }

        $dispatcher->assertComplete();
        $this->addToAssertionCount(1);
    }

    public function testAMissingHandlerIsNamedAtConstruction(): void
    {
        $dispatcher = $this->dispatcher()->register(SlashCommandName::Help, static function (): void {
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('/model');

        $dispatcher->assertComplete();
    }

    private function dispatcher(): SlashCommandDispatcher
    {
        $this->unknown = [];

        return new SlashCommandDispatcher(function (string $name): void {
            $this->unknown[] = $name;
        });
    }
}
