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

namespace App\Tests\Artifact\Search;

use App\Artifact\Search\PassageSplitter;
use PHPUnit\Framework\TestCase;

final class PassageSplitterTest extends TestCase
{
    public function testAShortSourceIsOnePassage(): void
    {
        self::assertSame([['offset' => 0, 'content' => "# Plan\n\nShip it."]], PassageSplitter::split("# Plan\n\nShip it.\n"));
        self::assertSame([], PassageSplitter::split(" \n\n"));
    }

    public function testALongSourceIsCutAtTheEndOfAParagraphAndEveryPassageSaysWhereItStarts(): void
    {
        $paragraphs = array_map(static fn (int $i): string => \sprintf('Paragraphe %d : %s', $i, str_repeat('é', 380)), range(1, 9));
        $source = implode("\n\n", $paragraphs);

        $passages = PassageSplitter::split($source);

        self::assertGreaterThan(1, \count($passages));
        foreach ($passages as $passage) {
            self::assertLessThanOrEqual(PassageSplitter::MAX_CHARS, mb_strlen($passage['content']));
            self::assertStringStartsWith('Paragraphe', $passage['content']);
            // offsets count characters: an accent is one, whatever its bytes
            self::assertStringStartsWith($passage['content'], mb_substr($source, $passage['offset']));
        }
        self::assertSame($paragraphs, explode("\n\n", implode("\n\n", array_column($passages, 'content'))));
    }

    public function testTextWithoutAnyBreakIsCutAtTheSizeOfAPassageAndNothingIsLost(): void
    {
        $source = str_repeat('x', 4000);

        $passages = PassageSplitter::split($source);

        self::assertSame([0, 1500, 3000], array_column($passages, 'offset'));
        self::assertSame($source, implode('', array_column($passages, 'content')));
    }
}
