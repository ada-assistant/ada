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

namespace App\Memory;

use App\Entity\MemoryFact;
use App\Entity\MemoryTheme;
use App\Enum\PrivacyLevel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reconciles a theme's facts against a target list of lines, matching on normalized content so an
 * unchanged fact keeps its row — hence its createdAt (render order) and its privacy.
 *
 * $scope limits which existing facts a diff may delete.
 *
 * Does not flush: the caller controls the transaction.
 */
final readonly class FactSync
{
    private const array WORD_ALIASES = [
        'deux' => '2', 'two' => '2', 'trois' => '3', 'three' => '3', 'quatre' => '4', 'four' => '4',
        'cinq' => '5', 'five' => '5', 'six' => '6', 'sept' => '7', 'seven' => '7', 'huit' => '8',
        'eight' => '8', 'neuf' => '9', 'nine' => '9', 'dix' => '10', 'ten' => '10',
    ];

    /**
     * Words that say nothing about what a fact is about. A fact is a sentence now, and its articles,
     * prepositions and pronouns filled the word sets: two long facts matched on "a une de sa pour",
     * while a richer sentence failed to absorb "A une fille" over a missing "une". Negations are
     * deliberately absent: "pas" is what separates "Aime le café" from "N'aime pas le café".
     */
    private const array STOP_WORDS = [
        'a', 'à', 'au', 'aux', 'avec', 'ce', 'ces', 'cet', 'cette', 'chez', 'd', 'dans', 'de', 'des', 'du', 'en',
        'est', 'et', 'il', 'elle', 'ils', 'elles', 'l', 'la', 'le', 'les', 'leur', 'leurs', 'lui', 'mais', 'n',
        'notre', 'nos', 'on', 'ont', 'ou', 'où', 'par', 'pour', 'qu', 'que', 'qui', 's', 'sa', 'se', 'ses', 'son',
        'sont', 'sur', 'un', 'une', 'y',
        'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'has', 'have', 'he', 'her', 'his', 'in', 'is',
        'it', 'its', 'of', 'on', 'or', 'she', 'that', 'the', 'their', 'they', 'this', 'to', 'with',
    ];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<string>                 $facts target content, in order — blank lines are dropped, exact
     *                                            duplicates (after normalization) collapse to one
     * @param non-empty-list<PrivacyLevel> $scope levels this diff may add to $level and delete from
     *
     * @return array{kept: int, added: int, removed: int}
     */
    public function apply(MemoryTheme $theme, array $facts, PrivacyLevel $level, array $scope): array
    {
        $target = [];
        foreach ($facts as $content) {
            $content = trim($content);
            if ('' === $content) {
                continue;
            }

            // first occurrence wins: a duplicate line in the same batch collapses rather than
            // producing two facts that would immediately re-merge on the next pass
            $target[self::normalize($content)] ??= $content;
        }

        $existing = [];
        foreach ($theme->getFacts() as $fact) {
            if (\in_array($fact->getPrivacy(), $scope, true)) {
                $existing[self::normalize((string) $fact->getContent())] = $fact;
            }
        }

        $kept = 0;
        $added = 0;

        foreach ($target as $key => $content) {
            if (isset($existing[$key])) {
                // matched: the row — and therefore its createdAt and its privacy — is untouched
                unset($existing[$key]);
                ++$kept;

                continue;
            }

            $theme->addFact((new MemoryFact())->setContent($content)->setPrivacy($level));
            ++$added;
        }

        // whatever is left in $existing was in scope but absent from the target: gone for real
        $removed = \count($existing);
        foreach ($existing as $fact) {
            $theme->removeFact($fact);
            $this->entityManager->remove($fact);
        }

        return ['kept' => $kept, 'added' => $added, 'removed' => $removed];
    }

    /**
     * The domain's one definition of "the same fact, reworded", shared so two normalizations
     * cannot drift apart.
     */
    public static function normalize(string $content): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $content)));
    }

    /**
     * The distinct content words of a fact, for comparing two facts without asking a model:
     * lowercased, accents kept (they change a word's meaning), punctuation and apostrophes split
     * words, stop words dropped.
     *
     * @return list<string>
     */
    public static function words(string $content, bool $contentOnly = true): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($content), $m);

        // "2 ans" and "deux ans" are one fact; "un"/"une" are stop words, articles as often as numbers
        $words = array_map(static fn (string $w): string => self::WORD_ALIASES[$w] ?? $w, $m[0]);

        if ($contentOnly) {
            $words = array_filter($words, static fn (string $w): bool => !\in_array($w, self::STOP_WORDS, true));
        }

        return array_values(array_unique($words));
    }

    /**
     * Whether $inner adds nothing to $outer: every content word of the first is in the second, and
     * there is at least one — a fact made of stop words alone says nothing to compare.
     *
     * @param list<string> $outer
     * @param list<string> $inner
     */
    public static function covers(array $outer, array $inner): bool
    {
        return [] !== $inner && [] === array_diff($inner, $outer);
    }

    /**
     * Whether two subjects name the same thing: the words of one are all in the other, so "Golf"
     * and "Volkswagen Golf" are one subject while "Seat Ateca" and "Seat Ibiza" are not. Every word
     * counts here, unlike covers(): a subject is a name, not a sentence ("Le Mans", "The Cure").
     */
    public static function sameSubject(string $a, string $b): bool
    {
        $wa = self::words($a, false);
        $wb = self::words($b, false);

        if ([] === $wa || [] === $wb) {
            return false;
        }

        return [] === array_diff($wa, $wb) || [] === array_diff($wb, $wa);
    }

    /**
     * The model-free stand-in for a subject: the first run of capitalised words that does not open
     * the sentence ("Possède une Seat Ateca" → "Seat Ateca", "Utilise Lightroom" → "Lightroom"),
     * null when there is none. Misses a common noun the model would name ("lavande"), so it only
     * serves when the model's own answer is unavailable.
     */
    public static function properNouns(string $content): ?string
    {
        if (1 !== preg_match('/(?<=\s)([\p{Lu}][\p{L}\p{N}\'-]*(?:\s+[\p{Lu}\p{N}][\p{L}\p{N}-]*)*)/u', trim($content), $m)) {
            return null;
        }

        return $m[1];
    }
}
