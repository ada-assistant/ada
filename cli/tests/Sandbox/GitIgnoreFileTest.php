<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Sandbox;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Sandbox\BubblewrapSandbox;
use Ada\Cli\Sandbox\GitIgnoreFile;
use Ada\Cli\Sandbox\SeatbeltSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use PHPUnit\Framework\TestCase;

final class GitIgnoreFileTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testTheConfiguredIgnoreFileOfTheHomeDirectoryIsFound(): void
    {
        $home = $this->home();
        file_put_contents($home.'/.gitignore_global', ".DS_Store\n");

        self::assertSame($home.'/.gitignore_global', GitIgnoreFile::locate($home, new DenyList(), static fn (): string => $home."/.gitignore_global\n"));
        self::assertNull(GitIgnoreFile::locate($home, new DenyList(), static fn (): ?string => null));
    }

    public function testAPathThatIsNotAHarmlessFileOfTheHomeDirectoryIsLeftHidden(): void
    {
        $home = $this->home();
        mkdir($home.'/.ssh');
        file_put_contents($home.'/.ssh/id_rsa', 'key');
        file_put_contents($home.'/.env', 'SECRET=1');
        file_put_contents($home.'/big', str_repeat('a', 300_000));
        file_put_contents($home.'/odd"name', 'x');
        symlink($home.'/.ssh/id_rsa', $home.'/ignore');
        $outside = $this->root.'/outside';
        file_put_contents($outside, 'x');

        foreach ([$home.'/.ssh/id_rsa', $home.'/.env', $home.'/big', $home.'/odd"name', $home.'/ignore', $home.'/missing', $outside, 'relative'] as $path) {
            self::assertNull(GitIgnoreFile::locate($home, new DenyList(), static fn (): string => $path), $path);
        }
    }

    public function testBothSandboxesShowTheFileAndNothingElseOfTheHomeDirectory(): void
    {
        $profile = (new SeatbeltSandbox('/Users/me', false, ['/Users/me/.gitignore_global']))->wrap('x', '/work', '/tmp/t', false, new DenyList())[2];
        $bwrap = implode(' ', (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me', false, ['/home/me/.gitignore_global']))->wrap('x', '/work', '/tmp/t', false, new DenyList()));

        self::assertStringContainsString('(allow file-read* (literal "/Users/me/.gitignore_global"))', $profile);
        self::assertLessThan(strpos($profile, '(deny file-read* file-write* (regex'), strpos($profile, '.gitignore_global'));
        self::assertStringContainsString('--ro-bind-try /home/me/.gitignore_global /home/me/.gitignore_global', $bwrap);
    }

    private function home(): string
    {
        $this->createWorkspace();
        $home = realpath($this->root).'/home';
        mkdir($home);
        $this->root = (string) realpath($this->root);

        return $home;
    }
}
