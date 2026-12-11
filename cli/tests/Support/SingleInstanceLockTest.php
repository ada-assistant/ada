<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Support;

use Ada\Cli\Support\SingleInstanceLock;
use PHPUnit\Framework\TestCase;

final class SingleInstanceLockTest extends TestCase
{
    public function testASecondLockOnTheSamePathFailsWhileTheFirstHoldsIt(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-lock-'.bin2hex(random_bytes(4)).'.lock';

        $first = new SingleInstanceLock($path);
        $second = new SingleInstanceLock($path);

        try {
            self::assertTrue($first->acquire());
            self::assertFalse($second->acquire());
        } finally {
            $first->release();
            @unlink($path);
        }
    }

    public function testTheLockIsReleasableAndReacquirable(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-lock-'.bin2hex(random_bytes(4)).'.lock';

        $first = new SingleInstanceLock($path);
        self::assertTrue($first->acquire());
        $first->release();

        $second = new SingleInstanceLock($path);

        try {
            self::assertTrue($second->acquire());
        } finally {
            $second->release();
            @unlink($path);
        }
    }

    /**
     * A lock file this process cannot even open must refuse to start by default — silently
     * waving it through is exactly the race (two sessions polling/answering the same device's RPC
     * mailbox) this lock exists to prevent, not a reason to skip the check.
     */
    public function testRefusesToStartWhenTheLockFileCannotBeOpened(): void
    {
        // a *file* where the lock's parent directory should be: mkdir() and fopen() both fail
        $blocker = sys_get_temp_dir().'/ada-cli-lock-blocker-'.bin2hex(random_bytes(4));
        file_put_contents($blocker, 'x');
        $path = $blocker.'/ada.lock';

        $lock = new SingleInstanceLock($path);

        try {
            self::assertFalse($lock->acquire());
            self::assertTrue($lock->openFailed());
        } finally {
            @unlink($blocker);
        }
    }

    public function testForceStartsAnywayWhenTheLockFileCannotBeOpened(): void
    {
        $blocker = sys_get_temp_dir().'/ada-cli-lock-blocker-'.bin2hex(random_bytes(4));
        file_put_contents($blocker, 'x');
        $path = $blocker.'/ada.lock';

        $lock = new SingleInstanceLock($path);

        try {
            self::assertTrue($lock->acquire(force: true));
            self::assertTrue($lock->openFailed());
        } finally {
            @unlink($blocker);
        }
    }

    public function testOpenFailedIsFalseOnAnOrdinarySuccessfulAcquire(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-lock-'.bin2hex(random_bytes(4)).'.lock';
        $lock = new SingleInstanceLock($path);

        try {
            self::assertTrue($lock->acquire());
            self::assertFalse($lock->openFailed());
        } finally {
            $lock->release();
            @unlink($path);
        }
    }

    public function testCreatesTheStateDirectoryIfMissing(): void
    {
        $dir = sys_get_temp_dir().'/ada-cli-lockdir-'.bin2hex(random_bytes(4));
        $path = $dir.'/ada.lock';

        $lock = new SingleInstanceLock($path);

        try {
            self::assertTrue($lock->acquire());
            self::assertDirectoryExists($dir);
        } finally {
            $lock->release();
            @unlink($path);
            @rmdir($dir);
        }
    }

    public function testTheGuardTakesTheLockOnceAndRefusesWhileAnotherProcessHoldsIt(): void
    {
        $path = sys_get_temp_dir().'/ada-cli-lock-'.bin2hex(random_bytes(4)).'.lock';
        $mine = new SingleInstanceLock($path);
        $theirs = new SingleInstanceLock($path);
        $guard = $mine->asGuard(false);

        try {
            self::assertNull($guard());
            self::assertNull($guard(), 'a second connection of the same process (a /login again) is not a second instance');
            $other = $theirs->asGuard(false)();
            self::assertStringContainsString('cannot run several ada at once', (string) $other);
        } finally {
            $mine->release();
            @unlink($path);
        }
    }

    public function testTheGuardSaysWhenTheLockFileCannotBeOpened(): void
    {
        $directory = sys_get_temp_dir().'/ada-cli-lock-dir-'.bin2hex(random_bytes(4));
        mkdir($directory);

        try {
            self::assertStringContainsString('--force', (string) (new SingleInstanceLock($directory))->asGuard(false)());
            self::assertNull((new SingleInstanceLock($directory))->asGuard(true)());
        } finally {
            @rmdir($directory);
        }
    }
}
