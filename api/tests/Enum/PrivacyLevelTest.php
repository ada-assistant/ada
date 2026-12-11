<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Enum;

use App\Enum\PrivacyLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrivacyLevelTest extends TestCase
{
    public function testFromConfigAcceptsTheDeclaredValues(): void
    {
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig('public'));
        self::assertSame(PrivacyLevel::PRIVATE, PrivacyLevel::fromConfig('private'));
    }

    /**
     * Fail-closed for a model: absent or unrecognised reads as PUBLIC — a model this install
     * cannot vouch for is treated as a third party, never trusted by omission.
     */
    public function testFromConfigDefaultsToPublicOnAnythingElse(): void
    {
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig(null));
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig(''));
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig('PRIVATE'));
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig('prviate'));
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig(true));
        self::assertSame(PrivacyLevel::PUBLIC, PrivacyLevel::fromConfig(['private']));
    }

    /**
     * @return list<array{PrivacyLevel, PrivacyLevel, bool}>
     */
    public static function canReadCases(): array
    {
        return [
            [PrivacyLevel::PRIVATE, PrivacyLevel::PRIVATE, true],
            [PrivacyLevel::PRIVATE, PrivacyLevel::PUBLIC, true],
            [PrivacyLevel::PUBLIC, PrivacyLevel::PUBLIC, true],
            [PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE, false],
        ];
    }

    #[DataProvider('canReadCases')]
    public function testCanRead(PrivacyLevel $reader, PrivacyLevel $classification, bool $expected): void
    {
        self::assertSame($expected, $reader->canRead($classification));
    }

    public function testReadablePrivateSeesBothLevelsPublicOnlyItself(): void
    {
        self::assertSame([PrivacyLevel::PUBLIC, PrivacyLevel::PRIVATE], PrivacyLevel::PRIVATE->readable());
        self::assertSame([PrivacyLevel::PUBLIC], PrivacyLevel::PUBLIC->readable());
    }

    public function testIsPrivate(): void
    {
        self::assertTrue(PrivacyLevel::PRIVATE->isPrivate());
        self::assertFalse(PrivacyLevel::PUBLIC->isPrivate());
    }
}
