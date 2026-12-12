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

/**
 * The one definition of "the same fact" for every path that lets a fact in (memory_save, the nightly
 * extraction, an import, a fact typed by hand) and for the cleanup of what is already stored. Pure:
 * no model, no database. A word comparison that is wrong must be wrong on the safe side, so every
 * guard turns a doubt into DISTINCT — a duplicate is harmless, a lost fact is not.
 */
final class FactMatcher
{
    /** share of the words two facts have in common from which they are candidates for the model */
    public const float CLOSE_THRESHOLD = 0.5;

    private const int MIN_STEM_CHARS = 3;

    // checked longest first, one at a time: "possède", "possédait" and "possèdent" meet on "possed"
    private const array SUFFIXES = ['ations', 'ation', 'ements', 'ement', 'aient', 'ings', 'ing', 'ions', 'ion', 'ait', 'ent', 'ons', 'ez', 'er', 'ed', 'es', 's', 'x', 'e'];

    private const string NEGATION = '/\b(?:pas|plus|jamais|not|no|never|aucun|aucune|sans|non)\b|n[\'’]t\b/u';

    private function __construct()
    {
    }

    public static function profile(string $text): FactProfile
    {
        $words = FactSync::words($text);
        $stems = array_values(array_unique(array_map(self::stem(...), $words)));
        $numbers = array_values(array_filter($stems, ctype_digit(...)));
        sort($numbers);

        return new FactProfile(
            FactSync::normalize($text),
            $stems,
            $numbers,
            1 === preg_match(self::NEGATION, mb_strtolower($text)),
            FactSync::properNouns($text),
        );
    }

    /** how $text relates to $existing: COVERED when $existing already says all of it, COVERS when it says more */
    public static function verdict(string $text, string $existing): MatchVerdict
    {
        return self::compare(self::profile($text), self::profile($existing));
    }

    public static function compare(FactProfile $new, FactProfile $existing): MatchVerdict
    {
        if ('' !== $new->normalized && $new->normalized === $existing->normalized) {
            return MatchVerdict::SAME;
        }

        // "Aime le café" is not what "N'aime pas le café" says, whatever words they share
        if ([] === $new->stems || [] === $existing->stems || $new->negated !== $existing->negated) {
            return MatchVerdict::DISTINCT;
        }

        $shared = \count(array_intersect($new->stems, $existing->stems));
        $newIn = $shared === \count($new->stems);
        $existingIn = $shared === \count($existing->stems);

        if ($newIn && $existingIn) {
            return MatchVerdict::SAME;
        }

        if ($newIn) {
            return MatchVerdict::COVERED;
        }

        if ($existingIn) {
            return MatchVerdict::COVERS;
        }

        if (self::similarity($new, $existing) < self::CLOSE_THRESHOLD || $shared < 2 || $new->numbers !== $existing->numbers) {
            return MatchVerdict::DISTINCT;
        }

        // two cars, two cities: the same sentence about another proper noun is another fact
        if (null !== $new->properNouns && null !== $existing->properNouns && !FactSync::sameSubject($new->properNouns, $existing->properNouns)) {
            return MatchVerdict::DISTINCT;
        }

        return MatchVerdict::CLOSE;
    }

    /**
     * The existing fact a new text is most related to: a fact it repeats before one it extends before
     * one it only resembles, the more words in common the better.
     *
     * @param list<FactProfile> $pool
     *
     * @return array{int, MatchVerdict}|null the position in $pool and the verdict, null when nothing is related
     */
    public static function nearest(FactProfile $new, array $pool): ?array
    {
        $best = null;
        $bestScore = -1.0;

        foreach ($pool as $i => $existing) {
            $verdict = self::compare($new, $existing);

            if (!$verdict->isRelated()) {
                continue;
            }

            $score = match ($verdict) {
                MatchVerdict::SAME => 4.0,
                MatchVerdict::COVERED => 3.0,
                MatchVerdict::COVERS => 2.0,
                default => 1.0,
            } + self::similarity($new, $existing);

            if ($score > $bestScore) {
                $best = [$i, $verdict];
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Whether a text written to replace several facts carries each of their numbers and each of their
     * proper nouns, and invents none: the check a model's rewriting passes before it is believed.
     *
     * @param list<string> $sources
     */
    public static function preservesDetails(string $merged, array $sources): bool
    {
        $numbers = [];
        $nouns = [];

        foreach ($sources as $source) {
            $numbers = [...$numbers, ...self::profile($source)->numbers];
            $nouns = [...$nouns, ...self::properNounWords($source)];
        }

        $numbers = array_values(array_unique($numbers));
        sort($numbers);
        $nouns = array_values(array_unique($nouns));
        sort($nouns);

        return $numbers === self::profile($merged)->numbers && $nouns === self::properNounWords($merged);
    }

    /**
     * The capitalised words that do not open a sentence, lowercased, sorted.
     *
     * @return list<string>
     */
    private static function properNounWords(string $text): array
    {
        preg_match_all('/(?<=[^\s.!?:]\s)\p{Lu}[\p{L}\p{N}\'’-]*/u', $text, $m);
        $words = array_values(array_unique(array_map(mb_strtolower(...), $m[0])));
        sort($words);

        return $words;
    }

    private static function similarity(FactProfile $a, FactProfile $b): float
    {
        $union = \count(array_unique([...$a->stems, ...$b->stems]));

        return 0 === $union ? 0.0 : \count(array_intersect($a->stems, $b->stems)) / $union;
    }

    private static function stem(string $word): string
    {
        if (ctype_digit($word)) {
            return $word;
        }

        $decomposed = \Normalizer::normalize($word, \Normalizer::NFD);
        $folded = false === $decomposed ? $word : (string) preg_replace('/\p{Mn}+/u', '', $decomposed);

        foreach (self::SUFFIXES as $suffix) {
            if (mb_strlen($folded) - mb_strlen($suffix) >= self::MIN_STEM_CHARS && str_ends_with($folded, $suffix)) {
                return mb_substr($folded, 0, -mb_strlen($suffix));
            }
        }

        return $folded;
    }
}
