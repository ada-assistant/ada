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

use App\Memory\SubjectSplitter;
use PHPUnit\Framework\TestCase;

/**
 * The rule that gives a recurring subject its own theme, on plain arrays: the model never decides
 * this, so every edge is PHP's to get right.
 */
final class SubjectSplitterTest extends TestCase
{
    /**
     * @param int|null $day the day the fact was said, as a day number; null for a fact typed by hand
     *
     * @return array{id: int, about: string|null, observed_at: string|null}
     */
    private static function fact(int $id, ?string $about, ?int $day): array
    {
        return ['id' => $id, 'about' => $about, 'observed_at' => null === $day ? null : \sprintf('2026-01-%02d', $day)];
    }

    public function testASubjectWithEnoughFactsFromEnoughDaysEarnsATheme(): void
    {
        $splits = (new SubjectSplitter(3, 2))->split([
            self::fact(1, 'Seat Ateca', 10),
            self::fact(2, 'Seat Ateca', 11),
            self::fact(3, 'Seat Ateca', 11),
            self::fact(4, 'Symfony', 10),
            self::fact(5, null, 12),
        ], ['Voiture'], 10);

        self::assertSame([['name' => 'Seat Ateca', 'facts' => [1, 2, 3]]], $splits);
    }

    public function testThreeFactsFromOneDayAreNotASubjectYet(): void
    {
        $facts = [self::fact(1, 'Ada', 10), self::fact(2, 'Ada', 10), self::fact(3, 'Ada', 10)];

        self::assertSame([], (new SubjectSplitter(3, 2))->split($facts, [], 10));
    }

    /** a fact typed by hand has no day: it counts as a fact, never as an occasion */
    public function testAFactWithoutADayCountsAsAFactOnly(): void
    {
        $facts = [self::fact(1, 'Ada', 10), self::fact(2, 'Ada', null), self::fact(3, 'Ada', null)];

        self::assertSame([], (new SubjectSplitter(3, 2))->split($facts, [], 10));
        self::assertCount(1, (new SubjectSplitter(3, 1))->split($facts, [], 10));
    }

    public function testASpellingContainedInAnotherIsTheSameSubjectAndTheFullestNameWins(): void
    {
        $splits = (new SubjectSplitter(3, 2))->split([
            self::fact(1, 'Golf', 10),
            self::fact(2, 'Volkswagen Golf', 11),
            self::fact(3, 'golf', 12),
        ], [], 10);

        self::assertSame([['name' => 'Volkswagen Golf', 'facts' => [1, 2, 3]]], $splits);
    }

    public function testASubjectThatAlreadyNamesAThemeCreatesNothing(): void
    {
        $facts = [self::fact(1, 'Symfony', 10), self::fact(2, 'Symfony', 11), self::fact(3, 'symfony', 12)];

        self::assertSame([], (new SubjectSplitter(3, 2))->split($facts, ['Symfony'], 10));
    }

    public function testTheRoomLeftUnderTheThemeCapIsRespected(): void
    {
        $facts = [
            self::fact(1, 'A', 10), self::fact(2, 'A', 11), self::fact(3, 'A', 12),
            self::fact(4, 'B', 10), self::fact(5, 'B', 11), self::fact(6, 'B', 12),
        ];

        self::assertCount(2, (new SubjectSplitter(3, 2))->split($facts, [], 5));
        self::assertCount(1, (new SubjectSplitter(3, 2))->split($facts, [], 1));
        self::assertSame([], (new SubjectSplitter(3, 2))->split($facts, [], 0));
    }

    public function testFactsFromSeveralThemesJoinTheSubjectTogether(): void
    {
        $splits = (new SubjectSplitter(3, 2))->split([
            self::fact(1, 'Lightroom', 10),
            self::fact(2, 'Lightroom', 11),
            self::fact(3, 'Lightroom', 12),
        ], [], 10);

        self::assertSame([1, 2, 3], $splits[0]['facts']);
    }

    /** "911" became an int array key and blew up sameSubject(): a Porsche owner lost their nightly pass */
    public function testANumericSubjectIsASubjectLikeAnyOther(): void
    {
        $splits = (new SubjectSplitter(3, 2))->split([
            self::fact(1, '911', 10),
            self::fact(2, 'Porsche 911', 11),
            self::fact(3, '911', 12),
        ], ['2024'], 10);

        self::assertSame([['name' => 'Porsche 911', 'facts' => [1, 2, 3]]], $splits);
    }

    /** a theme "Golf" must not be re-created as "Volkswagen Golf" with its facts moved out of it */
    public function testASpellingOfAnExistingThemeCreatesNothing(): void
    {
        $facts = [self::fact(1, 'Volkswagen Golf', 10), self::fact(2, 'Volkswagen Golf', 11), self::fact(3, 'Golf', 12)];

        self::assertSame([], (new SubjectSplitter(3, 2))->split($facts, ['Golf'], 10));
        self::assertSame([], (new SubjectSplitter(3, 2))->split([self::fact(1, 'Golf', 10), self::fact(2, 'Golf', 11), self::fact(3, 'golf', 12)], ['Volkswagen Golf'], 10));
    }
}
