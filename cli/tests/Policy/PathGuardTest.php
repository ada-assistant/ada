<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Policy;

use Ada\Cli\Policy\DenyList;
use Ada\Cli\Policy\PathGuard;
use Ada\Cli\Policy\PathRefusedException;
use Ada\Cli\Policy\Workspace;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

final class PathGuardTest extends TestCase
{
    private string $root;
    private PathGuard $guard;

    #[Before]
    protected function setUpWorkspace(): void
    {
        $this->root = sys_get_temp_dir().'/ada-cli-pathguard-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/sub', recursive: true);
        file_put_contents($this->root.'/file.txt', 'hello');
        file_put_contents($this->root.'/sub/nested.txt', 'nested');

        $this->guard = new PathGuard(Workspace::open($this->root), new DenyList());
    }

    #[After]
    protected function tearDownWorkspace(): void
    {
        $this->removeRecursively($this->root);
    }

    public function testResolvesAnExistingFileInsideTheRoot(): void
    {
        self::assertSame(realpath($this->root.'/file.txt'), $this->guard->resolve('file.txt'));
    }

    public function testResolvesANestedExistingFile(): void
    {
        self::assertSame(realpath($this->root.'/sub/nested.txt'), $this->guard->resolve('sub/nested.txt'));
    }

    public function testResolvesANonExistentTargetUnderAnExistingDirectory(): void
    {
        $resolved = $this->guard->resolve('sub/new-file.txt');

        self::assertSame(realpath($this->root.'/sub').'/new-file.txt', $resolved);
    }

    public function testResolvesTheRootItself(): void
    {
        self::assertSame(realpath($this->root), $this->guard->resolve('.'));
    }

    public function testRejectsADotDotEscape(): void
    {
        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('../outside.txt');
    }

    public function testRejectsADotDotEscapeThatDoesNotExistYet(): void
    {
        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('sub/../../outside/new.txt');
    }

    public function testDotDotThatStaysInsideTheRootIsAccepted(): void
    {
        self::assertSame(realpath($this->root.'/file.txt'), $this->guard->resolve('sub/../file.txt'));
    }

    public function testRejectsAnAbsolutePathOutsideTheRoot(): void
    {
        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('/etc/passwd');
    }

    public function testRejectsANulByte(): void
    {
        $this->expectException(PathRefusedException::class);

        $this->guard->resolve("file.txt\0.png");
    }

    public function testRejectsASymlinkEscapingTheRoot(): void
    {
        $outside = sys_get_temp_dir().'/ada-cli-pathguard-outside-'.bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside.'/secret.txt', 'nope');
        symlink($outside, $this->root.'/escape');

        try {
            $this->expectException(PathRefusedException::class);

            $this->guard->resolve('escape/secret.txt');
        } finally {
            $this->removeRecursively($outside);
        }
    }

    public function testRejectsAPathDeniedByTheDenyList(): void
    {
        file_put_contents($this->root.'/.env', 'SECRET=1');

        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('.env');
    }

    public function testRejectsANestedDeniedDirectory(): void
    {
        mkdir($this->root.'/.ssh');
        file_put_contents($this->root.'/.ssh/id_rsa', 'nope');

        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('.ssh/id_rsa');
    }

    public function testADifferentlyCasedPathNeverEscapesTheRoot(): void
    {
        // On a case-insensitive-but-case-preserving filesystem (macOS's default), realpath()
        // does not normalize the case back to what's on disk — "FILE.TXT" and "file.txt" can
        // resolve to two differently-spelled strings for the very same inode. That's fine: the
        // one invariant PathGuard must hold regardless is containment, not canonicalization.
        $resolved = $this->guard->resolve(strtoupper('FILE.TXT'));
        $root = $this->guard->resolve('.');

        self::assertTrue($resolved === $root || str_starts_with($resolved, $root.'/'));
    }

    public function testTheRefusalMessageNeverRevealsWhetherThePathExists(): void
    {
        file_put_contents($this->root.'/.env', 'SECRET=1'); // denied and exists

        try {
            $this->guard->resolve('.env');
            self::fail('Expected a PathRefusedException.');
        } catch (PathRefusedException $existing) {
        }

        try {
            $this->guard->resolve('.env.does-not-exist'); // denied by glob, never created
            self::fail('Expected a PathRefusedException.');
        } catch (PathRefusedException $missing) {
        }

        try {
            $this->guard->resolve('../outside.txt'); // outside the root entirely, never created
            self::fail('Expected a PathRefusedException.');
        } catch (PathRefusedException $outside) {
        }

        self::assertSame($existing->getMessage(), $missing->getMessage());
        self::assertSame($existing->getMessage(), $outside->getMessage());
    }

    private function removeRecursively(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $this->removeRecursively($path.'/'.$entry);
        }

        rmdir($path);
    }

    public function testAReadOnlyGuardReadsOutsideTheBaseButNeverASecret(): void
    {
        $outside = sys_get_temp_dir().'/ada-cli-outside-'.bin2hex(random_bytes(4));
        mkdir($outside.'/.ssh', recursive: true);
        file_put_contents($outside.'/notes.txt', 'n');
        file_put_contents($outside.'/.env', 'SECRET=1');
        file_put_contents($outside.'/.ssh/id_rsa', 'k');
        $guard = new PathGuard(Workspace::openReadOnly($this->root, new DenyList()), new DenyList());

        try {
            self::assertSame(realpath($outside.'/notes.txt'), $guard->resolve($outside.'/notes.txt'));
            self::assertSame(realpath($this->root.'/file.txt'), $guard->resolve('file.txt'));
            self::assertSame('/', $guard->resolve('/'));
            self::assertTrue($guard->readsWholeFilesystem());
            self::assertSame(realpath($this->root), $guard->base());

            $refused = 0;
            foreach ([$outside.'/.env', $outside.'/.ssh/id_rsa', $outside.'/.ssh'] as $denied) {
                try {
                    $guard->resolve($denied);
                } catch (PathRefusedException) {
                    ++$refused;
                }
            }
            self::assertSame(3, $refused);
        } finally {
            $this->removeRecursively($outside);
        }
    }

    public function testAReadOnlyGuardDeniesTheSystemSecretsAnywhere(): void
    {
        $guard = new PathGuard(Workspace::openReadOnly($this->root, new DenyList()), new DenyList());

        foreach (['/etc/shadow', '/private/etc/shadow', '/Users/me/Library/Keychains/login.keychain-db', '/home/me/.password-store/x.gpg', '/home/me/.aws/credentials'] as $path) {
            self::assertTrue($guard->isDenied($path), $path);
        }
        self::assertFalse($guard->isDenied('/etc/hosts'));
    }

    public function testAReadOnlyGuardStillResolvesDotDotThroughSymlinksBeforeJudging(): void
    {
        mkdir($this->root.'/.ssh');
        file_put_contents($this->root.'/.ssh/id_rsa', 'k');
        symlink($this->root.'/.ssh', $this->root.'/innocent');
        $guard = new PathGuard(Workspace::openReadOnly($this->root, new DenyList()), new DenyList());

        $this->expectException(PathRefusedException::class);

        $guard->resolve('innocent/id_rsa');
    }

    public function testANormalGuardStillRefusesAPathOutsideItsRoot(): void
    {
        $this->expectException(PathRefusedException::class);

        $this->guard->resolve('/etc/hosts');
    }
}
