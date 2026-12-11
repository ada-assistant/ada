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

use App\Enum\MediaKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaKindTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testFinfoSpellingsAreFoldedOntoOne(string $detected, string $canonical): void
    {
        self::assertSame($canonical, MediaKind::canonicalMime($detected));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spellings(): iterable
    {
        yield 'wav' => ['audio/x-wav', 'audio/wav'];
        yield 'ogg' => ['application/ogg', 'audio/ogg'];
        yield 'aac' => ['audio/x-hx-aac-adts', 'audio/aac'];
        yield 'm4a' => ['audio/x-m4a', 'audio/mp4'];
        yield 'already canonical' => ['video/mp4', 'video/mp4'];
    }

    public function testEveryKindKnowsTheExtensionOfItsOwnTypesOnly(): void
    {
        self::assertSame('png', MediaKind::extensionForMime('image/png'));
        self::assertSame('mp3', MediaKind::extensionForMime('audio/mpeg'));
        self::assertSame('mp4', MediaKind::extensionForMime('video/mp4'));
        self::assertSame('m4a', MediaKind::extensionForMime('audio/mp4'));
        self::assertSame('xlsx', MediaKind::extensionForMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        self::assertSame('bin', MediaKind::extensionForMime('image/svg+xml'));

        foreach (MediaKind::cases() as $kind) {
            foreach (array_keys($kind->extensions()) as $mime) {
                // a file is a text or a document, never a type a browser would play or draw
                self::assertMatchesRegularExpression(MediaKind::File === $kind ? '#^(text|application)/#' : '#^'.$kind->value.'/#', $mime);
            }
        }
    }

    public function testNoKindSharesATypeWithAnother(): void
    {
        $all = [];
        foreach (MediaKind::cases() as $kind) {
            $all = [...$all, ...array_keys($kind->extensions())];
        }

        self::assertSame($all, array_values(array_unique($all)));
    }
}
