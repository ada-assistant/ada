<?php

declare(strict_types=1);

namespace Ada\Cli\Tests;

use Ada\Cli\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testTheSourceTreeIsADevelopmentBuild(): void
    {
        self::assertTrue(Version::isDev());
        self::assertFalse(Version::isDev('1.2.3'));
        self::assertFalse(Version::isDev('1.2.3-rc1'));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: string, 2: bool}>
     */
    public static function cases(): iterable
    {
        yield 'older' => ['1.2.0', '1.1.9', true];
        yield 'equal' => ['1.2.0', '1.2.0', false];
        yield 'newer' => ['1.2.0', '1.3.0', false];
        yield 'development build is never older' => ['1.2.0', '0.0.0-dev', false];
        yield 'no minimum' => [null, '0.0.1', false];
        yield 'empty minimum' => ['', '0.0.1', false];
    }

    #[DataProvider('cases')]
    public function testIsOlderThan(?string $minimum, string $version, bool $older): void
    {
        self::assertSame($older, Version::isOlderThan($minimum, $version));
    }
}
