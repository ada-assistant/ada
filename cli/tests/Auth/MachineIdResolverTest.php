<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Auth;

use Ada\Cli\Auth\MachineIdResolver;
use PHPUnit\Framework\TestCase;

/**
 * MachineIdResolver::resolve() branches on \PHP_OS_FAMILY and shells out to a platform-specific
 * command (or reads a well-known file) with no injection point — by design, per the "don't add a
 * constructor parameter just for testability" rule. So this suite exercises resolve()'s public
 * contract on whatever platform actually runs the test suite, plus the self-generated fallback in
 * isolation (it is reachable directly, with no OS-specific command involved). The two OS-specific
 * private resolvers themselves (macOsPlatformUuid/linuxMachineId) are not independently exercised
 * here — they would need either real OS-specific binaries/files this suite cannot control, or a
 * refactor for injectability that was deliberately avoided.
 */
final class MachineIdResolverTest extends TestCase
{
    public function testResolveIsStableAcrossCalls(): void
    {
        $resolver = new MachineIdResolver();

        self::assertSame($resolver->resolve(), $resolver->resolve());
    }

    public function testResolveEndsWithTheCurrentOsUsername(): void
    {
        $id = (new MachineIdResolver())->resolve();

        self::assertStringContainsString('|', $id);
        self::assertStringEndsWith('|'.(get_current_user() ?: 'unknown'), $id);
    }

    public function testResolveIsNeverEmpty(): void
    {
        self::assertNotSame('', (new MachineIdResolver())->resolve());
    }
}
