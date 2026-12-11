<?php

declare(strict_types=1);

namespace Ada\Cli\Tests\Sandbox;

use Ada\Cli\Sandbox\BubblewrapSandbox;
use Ada\Cli\Sandbox\SandboxFactory;
use PHPUnit\Framework\TestCase;

final class SandboxFactoryTest extends TestCase
{
    public function testLinuxUsesBubblewrapWhenItIsInstalled(): void
    {
        $sandbox = SandboxFactory::detect('Linux', '/', static fn (string $name): ?string => 'bwrap' === $name ? '/usr/bin/bwrap' : null);

        self::assertInstanceOf(BubblewrapSandbox::class, $sandbox);
    }

    public function testLinuxWithoutBubblewrapHasNoSandbox(): void
    {
        self::assertNull(SandboxFactory::detect('Linux', '/', static fn (): ?string => null));
    }

    public function testAnUnsupportedSystemHasNoSandbox(): void
    {
        self::assertNull(SandboxFactory::detect('Windows', '/', static fn (): string => 'x'));
    }

    public function testWithoutAHomeDirectoryThereIsNoSandbox(): void
    {
        self::assertNull(SandboxFactory::detect('Linux', '', static fn (): string => '/usr/bin/bwrap'));
    }
}
