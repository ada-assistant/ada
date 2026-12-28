<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Sandbox;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Sandbox\BubblewrapSandbox;
use Ada\Cli\Sandbox\NoSandbox;
use Ada\Cli\Sandbox\SandboxException;
use Ada\Cli\Sandbox\SandboxFactory;
use Ada\Cli\Sandbox\SeatbeltSandbox;
use PHPUnit\Framework\TestCase;

final class SandboxWrapTest extends TestCase
{
    public function testSeatbeltPassesPathsAsParametersNeverInTheProfile(): void
    {
        $argv = (new SeatbeltSandbox('/Users/me'))->wrap('make test', '/work/app', '/tmp/ada-1', false, new DenyList());

        self::assertSame(SeatbeltSandbox::BINARY, $argv[0]);
        self::assertSame(['/bin/sh', '-c', 'make test'], \array_slice($argv, -3));
        self::assertContains('ROOT=/work/app', $argv);
        self::assertContains('HOME=/Users/me', $argv);
        self::assertContains('TMP=/tmp/ada-1', $argv);

        $profile = $argv[array_search('-p', $argv, true) + 1];
        self::assertStringNotContainsString('/Users/me', $profile);
        // the root only reaches the profile as bracket-escaped regex text, never as a rule path
        self::assertStringNotContainsString('(subpath "/work/app")', $profile);
        self::assertStringContainsString('(subpath (param "ROOT"))', $profile);
        self::assertStringContainsString('(deny default)', $profile);
    }

    public function testSeatbeltOpensTheNetworkOnlyWhenAsked(): void
    {
        $sandbox = new SeatbeltSandbox('/Users/me');

        $closed = $sandbox->wrap('curl x', '/work', '/tmp/t', false, new DenyList())[2];
        $open = $sandbox->wrap('curl x', '/work', '/tmp/t', true, new DenyList())[2];

        self::assertStringNotContainsString('network', $closed);
        self::assertStringContainsString('(allow network*)', $open);
    }

    public function testSeatbeltDeniesTheProtectedPathsOfTheWorkspaceLast(): void
    {
        $profile = (new SeatbeltSandbox('/Users/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList())[2];

        $denyRule = strrpos($profile, '(deny file-read* file-write* (regex');
        self::assertNotFalse($denyRule);
        self::assertGreaterThan(strrpos($profile, '(allow file-write*'), $denyRule);
        self::assertStringContainsString('^/work/([^/]*/)*([.][eE][nN][vV])(/.*)?$', $profile);
    }

    public function testAGitConfigIsReadableOnlyWhenItHoldsNoCredential(): void
    {
        $root = sys_get_temp_dir().'/ada-wrap-'.bin2hex(random_bytes(4));
        mkdir($root.'/.git', 0o755, true);
        $allow = '(allow file-read* (literal (string-append (param "ROOT") "/.git/config")))';
        $profile = static fn (): string => (new SeatbeltSandbox('/Users/me'))->wrap('x', $root, '/tmp/t', false, new DenyList())[2];
        $bwrap = static fn (): array => (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me'))->wrap('x', $root, '/tmp/t', false, new DenyList());

        try {
            file_put_contents($root.'/.git/config', "[remote \"origin\"]\n\turl = git@example.com:me/repo.git\n");
            self::assertStringContainsString($allow, $profile());
            // given back after the rule that denies it, and before the rules nothing overrides
            self::assertGreaterThan(strpos($profile(), '(deny file-read* file-write* (regex'), strpos($profile(), $allow));
            self::assertLessThan(strrpos($profile(), '(deny file-read* file-write* (regex'), strpos($profile(), $allow));
            self::assertStringContainsString(implode(' ', ['--ro-bind', $root.'/.git/config', $root.'/.git/config']), implode(' ', $bwrap()));

            file_put_contents($root.'/.git/config', "[remote \"origin\"]\n\turl = https://me:token@example.com/repo.git\n");
            self::assertStringNotContainsString($allow, $profile());
            self::assertStringContainsString(implode(' ', ['--ro-bind', '/dev/null', $root.'/.git/config']), implode(' ', $bwrap()));
        } finally {
            unlink($root.'/.git/config');
            rmdir($root.'/.git');
            rmdir($root);
        }
    }

    public function testBubblewrapBindsOnlyTheWorkspaceAndTheTemporaryDirectoryWritable(): void
    {
        $argv = (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me'))->wrap('ls', '/work/app', '/tmp/ada-1', false, new DenyList());

        self::assertSame('/usr/bin/bwrap', $argv[0]);
        self::assertSame(['/bin/sh', '-c', 'ls'], \array_slice($argv, -3));
        self::assertSame(['--ro-bind', '/', '/'], $this->triple($argv, '--ro-bind'));
        self::assertSame(['--tmpfs', '/home/me'], \array_slice($argv, (int) array_search('/home/me', $argv, true) - 1, 2));
        self::assertSame(['--bind', '/work/app', '/work/app'], $this->triple($argv, '--bind'));
        self::assertContains('--unshare-net', $argv);
        self::assertContains('--die-with-parent', $argv);
        self::assertContains('--unshare-pid', $argv);
    }

    public function testBubblewrapKeepsTheNetworkNamespaceOnlyWhenAsked(): void
    {
        $argv = (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me'))->wrap('curl x', '/work', '/tmp/t', true, new DenyList());

        self::assertNotContains('--unshare-net', $argv);
    }

    public function testSeatbeltRefusesAWorkspacePathTooLongToProtect(): void
    {
        $this->expectException(SandboxException::class);

        (new SeatbeltSandbox('/Users/me'))->wrap('x', '/'.str_repeat('a', 1200), '/tmp/t', false, new DenyList());
    }

    public function testToolchainDirectoriesStayReadableButNeverCredentialOnes(): void
    {
        $profile = (new SeatbeltSandbox('/Users/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList())[2];
        $bwrap = (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList());

        self::assertStringContainsString('"/.nvm"', $profile);
        self::assertContains('/home/me/.nvm', $bwrap);
        foreach (['.ssh', '.aws', '.config/gh'] as $secret) {
            self::assertStringNotContainsString($secret, $profile);
            self::assertNotContains('/home/me/'.$secret, $bwrap);
        }
    }

    public function testNoSandboxJustRunsTheShell(): void
    {
        self::assertSame(['/bin/sh', '-c', 'echo hi'], (new NoSandbox())->wrap('echo hi', '/work', '/tmp/t', false, new DenyList()));
    }

    /**
     * @param list<string> $argv
     *
     * @return list<string>
     */
    private function triple(array $argv, string $flag): array
    {
        return \array_slice($argv, (int) array_search($flag, $argv, true), 3);
    }

    public function testASeatbeltReadOnlyProfileReadsEverywhereAndWritesOnlyToItsTemporaryDirectory(): void
    {
        $argv = (new SeatbeltSandbox('/Users/me', readOnly: true))->wrap('ls /', '/', '/tmp/ada-1', true, new DenyList());
        $profile = $argv[array_search('-p', $argv, true) + 1];

        self::assertStringContainsString('(allow file-read*)', $profile);
        self::assertStringNotContainsString('(deny file-read* (subpath (param "HOME")))', $profile);
        self::assertStringNotContainsString('(subpath (param "ROOT"))', $profile);
        self::assertStringContainsString('(allow file-write* (subpath (param "TMP"))', $profile);
        // asked for the network, a read-only sandbox still never opens it
        self::assertStringNotContainsString('network', $profile);
        self::assertGreaterThan(strrpos($profile, '(allow file-write*'), strrpos($profile, '(deny file-read* file-write* (regex'));
        self::assertStringContainsString('^/([^/]*/)*([.][eE][nN][vV])(/.*)?$', $profile);
    }

    public function testBubblewrapReadOnlyBindsNothingWritableButTheTemporaryDirectory(): void
    {
        $argv = (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me', readOnly: true))->wrap('ls', '/', '/tmp/ada-1', true, new DenyList());

        self::assertSame(['--bind', '/tmp/ada-1', '/tmp/ada-1'], $this->triple($argv, '--bind'));
        self::assertSame(1, \count(array_keys($argv, '--bind', true)));
        self::assertNotContains('/home/me', $argv, 'the home directory is readable, not hidden');
        self::assertContains('--unshare-net', $argv);
        self::assertSame(['--ro-bind', '/', '/'], $this->triple($argv, '--ro-bind'));
    }

    public function testTheFactoryHandsBackAReadOnlySandboxOnRequest(): void
    {
        $find = static fn (string $name): string => '/usr/bin/'.$name;

        $linux = SandboxFactory::detect('Linux', '/home/me', $find, readOnly: true);
        self::assertInstanceOf(BubblewrapSandbox::class, $linux);
        self::assertNotContains('/home/me', $linux->wrap('ls', '/', '/tmp/t', false, new DenyList()));
    }
}
