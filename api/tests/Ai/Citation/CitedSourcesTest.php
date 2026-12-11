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

namespace App\Tests\Ai\Citation;

use App\Ai\Citation\CitedSources;
use PHPUnit\Framework\TestCase;

final class CitedSourcesTest extends TestCase
{
    private const SOURCES = [
        ['index' => 1, 'name' => 'A'],
        ['index' => 2, 'name' => 'B'],
        ['index' => 3, 'name' => 'C'],
    ];

    public function testKeepsCitedSourcesWithTheirOwnNumber(): void
    {
        $kept = CitedSources::filter('Yes [3]. Also [1].', self::SOURCES);

        self::assertSame([1, 3], array_column($kept, 'index'));
    }

    public function testACitationInsideCodeDoesNotCount(): void
    {
        $text = "Use `a[2]` here.\n```php\n\$x[3] = 1;\n```\nDone [1].";

        self::assertSame([1], array_column(CitedSources::filter($text, self::SOURCES), 'index'));
    }

    public function testNoCitationKeepsNothing(): void
    {
        self::assertSame([], CitedSources::filter('No marker here.', self::SOURCES));
    }

    public function testAnUnknownNumberKeepsNothingElse(): void
    {
        self::assertSame([], CitedSources::filter('Odd [9].', self::SOURCES));
    }
}
