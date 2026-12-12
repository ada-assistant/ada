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

namespace App\Tests\Memory;

use App\Memory\FactMatcher;
use App\Memory\MatchVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FactMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, MatchVerdict}>
     */
    public static function pairs(): iterable
    {
        /** @var array<string, array{string, string, MatchVerdict}> $pairs */
        $pairs = require __DIR__.'/fixtures/fact_pairs.php';

        yield from $pairs;
    }

    #[DataProvider('pairs')]
    public function testTheCorpusKeepsItsVerdicts(string $new, string $existing, MatchVerdict $expected): void
    {
        self::assertSame($expected, FactMatcher::verdict($new, $existing));
    }

    public function testNearestPrefersWhatIsRepeatedToWhatIsMerelyClose(): void
    {
        $pool = array_map(FactMatcher::profile(...), [
            'Possède une Seat Ibiza',
            'A une Volkswagen Golf 2017',
            'Possède une Golf de 2017',
        ]);

        self::assertSame([2, MatchVerdict::SAME], FactMatcher::nearest(FactMatcher::profile('Possède une Golf de 2017'), $pool));
    }

    public function testNearestAmongFactsItExtendsTakesTheOneWithMostWordsInCommon(): void
    {
        $pool = array_map(FactMatcher::profile(...), [
            'Possède une Golf',
            'Possède une Golf de 2017 grise',
        ]);

        self::assertSame([1, MatchVerdict::COVERS], FactMatcher::nearest(FactMatcher::profile('Possède une Golf de 2017 grise achetée neuve'), $pool));
    }

    public function testNearestIsNullWhenNothingIsRelated(): void
    {
        $pool = array_map(FactMatcher::profile(...), ['A une fille de 4 ans', 'Utilise Lightroom']);

        self::assertNull(FactMatcher::nearest(FactMatcher::profile('Habite à Nantes'), $pool));
        self::assertNull(FactMatcher::nearest(FactMatcher::profile('Habite à Nantes'), []));
    }

    public function testOnlyTheSafeVerdictsCountAsKnown(): void
    {
        self::assertTrue(MatchVerdict::SAME->isKnown());
        self::assertTrue(MatchVerdict::COVERED->isKnown());
        self::assertFalse(MatchVerdict::COVERS->isKnown());
        self::assertFalse(MatchVerdict::CLOSE->isKnown());
        self::assertFalse(MatchVerdict::DISTINCT->isRelated());
    }

    public function testAMergedTextMustCarryEveryNumberAndNameOfItsSourcesAndInventNone(): void
    {
        $sources = ['Possède une Golf de 2017', 'Roule en Seat Ateca depuis 2021'];

        self::assertTrue(FactMatcher::preservesDetails('Possède une Golf de 2017 et roule en Seat Ateca depuis 2021', $sources));
        self::assertFalse(FactMatcher::preservesDetails('Possède une Golf et roule en Seat Ateca depuis 2021', $sources));
        self::assertFalse(FactMatcher::preservesDetails('Possède une Golf de 2017 et roule en Seat Ateca depuis 2022', $sources));
        self::assertFalse(FactMatcher::preservesDetails('Possède une Golf de 2017 et roule en Seat depuis 2021', $sources));
        self::assertFalse(FactMatcher::preservesDetails('Possède une Golf de 2017 et roule en Seat Ateca à Lyon depuis 2021', $sources));
    }

    public function testACapitalisedWordOpeningASentenceIsNotAName(): void
    {
        self::assertTrue(FactMatcher::preservesDetails('Possède une Golf. Utilise Lightroom', ['Possède une Golf', 'Utilise Lightroom']));
    }
}
