<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Sandbox;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\Workspace;
use Ada\Cli\Sandbox\BubblewrapSandbox;
use Ada\Cli\Sandbox\PackageCaches;
use Ada\Cli\Sandbox\SeatbeltSandbox;
use Ada\Cli\Tests\Tool\RecordingSandbox;
use Ada\Cli\Tests\Tool\WorkspaceFixtureTrait;
use Ada\Cli\Tool\ShellRun;
use PHPUnit\Framework\TestCase;

final class PackageCachesTest extends TestCase
{
    use WorkspaceFixtureTrait;

    public function testEachWorkspaceHasItsOwnCache(): void
    {
        $here = PackageCaches::forWorkspace('/work/here', '/home/me/.cache/ada');
        $there = PackageCaches::forWorkspace('/work/there', '/home/me/.cache/ada');

        self::assertStringStartsWith('/home/me/.cache/ada/packages/', $here->directory);
        self::assertNotSame($here->directory, $there->directory);
        self::assertSame($here->directory, PackageCaches::forWorkspace('/work/here', '/home/me/.cache/ada')->directory);
    }

    public function testACommandIsPointedAtTheCacheAndTheSandboxIsToldAboutIt(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();
        $caches = new PackageCaches($this->root.'/.cache-of-the-test');
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $sandbox, caches: $caches);

        $result = json_decode($tool->call(['command' => 'echo "$npm_config_cache|$COMPOSER_HOME|$PIP_CACHE_DIR"']), true, flags: \JSON_THROW_ON_ERROR);

        $directory = realpath($caches->directory);
        self::assertSame($directory.'/npm|'.$directory.'/composer|'.$directory."/pip\n", $result['stdout']);
        self::assertSame($directory, $sandbox->calls[0]['cache']);
        self::assertSame(0o700, fileperms((string) $directory) & 0o777);
    }

    public function testACacheReplacedByALinkIsNotUsed(): void
    {
        $this->createWorkspace();
        mkdir($this->root.'/elsewhere');
        mkdir($this->root.'/packages');
        symlink($this->root.'/elsewhere', $this->root.'/packages/abc');

        self::assertNull((new PackageCaches($this->root.'/packages/abc'))->ensure());
        self::assertNotNull((new PackageCaches($this->root.'/packages/def'))->ensure());
    }

    public function testWithoutACacheNothingChanges(): void
    {
        $this->createWorkspace();
        $sandbox = new RecordingSandbox();
        $tool = new ShellRun(new PathGuard(Workspace::open($this->root), new DenyList()), $sandbox);

        $tool->call(['command' => 'true']);

        self::assertArrayNotHasKey('cache', $sandbox->calls[0]);
    }

    public function testTheSandboxesOpenTheCacheAndNothingElse(): void
    {
        $profile = (new SeatbeltSandbox('/Users/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList(), '/Users/me/.cache/ada/packages/abc');
        self::assertContains('CACHE=/Users/me/.cache/ada/packages/abc', $profile);
        // given before the denials, so that it gives nothing of the deny list back
        self::assertLessThan(strpos($profile[2], '(deny file-read* file-write* (regex'), strpos($profile[2], '(allow file-read* file-write* (subpath (param "CACHE")))'));

        self::assertStringContainsString('(deny file-write-unlink (literal (param "CACHE")))', substr($profile[2], (int) strpos($profile[2], '(subpath (param "CACHE"))')));

        self::assertStringNotContainsString('CACHE', (new SeatbeltSandbox('/Users/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList())[2]);
        // a read-only session writes nowhere but its temporary directory
        self::assertStringNotContainsString('CACHE', (new SeatbeltSandbox('/Users/me', true))->wrap('x', '/work', '/tmp/t', false, new DenyList(), '/c')[2]);

        $bwrap = implode(' ', (new BubblewrapSandbox('/usr/bin/bwrap', '/home/me'))->wrap('x', '/work', '/tmp/t', false, new DenyList(), '/home/me/.cache/ada/packages/abc'));
        self::assertStringContainsString('--bind /home/me/.cache/ada/packages/abc /home/me/.cache/ada/packages/abc', $bwrap);
    }
}
