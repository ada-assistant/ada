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
 * What a fact written by a model may claim, checked against what the user actually said: the numbers
 * of a fact must be the user's own, and a search or a purchase in progress is not a lasting state.
 * Shared by the extraction and by the dream pass, which hold their output to the same standard.
 */
final class Grounding
{
    /** spelled-out numbers a fact may use for a digit the user wrote in letters, and the other way round */
    private const array NUMBER_WORDS = [
        1 => ['un', 'une', 'one'], 2 => ['deux', 'two'], 3 => ['trois', 'three'], 4 => ['quatre', 'four'],
        5 => ['cinq', 'five'], 6 => ['six'], 7 => ['sept', 'seven'], 8 => ['huit', 'eight'],
        9 => ['neuf', 'nine'], 10 => ['dix', 'ten'], 11 => ['onze', 'eleven'], 12 => ['douze', 'twelve'],
    ];

    /**
     * What a fact never starts with: a purchase or a search in progress is not a lasting state, and
     * the model writes them anyway. A plan verb only counts in front of a purchase ("Veut acheter"):
     * a stated project or position ("Veut comprendre l'entraînement de modèles") is a fact.
     */
    public const string TRANSIENT_START = '/^(?:cherche|recherche|compare|ach[eè]te|looking for|is looking|is buying|compares?|(?:veut|souhaite|voudrait|wants? to|plans? to|is planning to)\s+(?:acheter|trouver|buy|find))\b/iu';

    /**
     * The text a number of a fact may come from: the user's own lines, and the assistant's line right
     * before a short "yes" of the user's, which confirms what it said ("You have a 2017 Golf, right?" /
     * "Yes"). A message keeps its own line breaks when rendered, so a block is read from its "User : "
     * opener up to the next "Assistant : " one: keeping only the prefixed lines lost every number a
     * pasted list or a second paragraph carried, and the facts built on them with it.
     */
    public static function userText(string $document): string
    {
        /** @var list<array{bool, string}> $blocks whether it is the user's, and its text */
        $blocks = [];

        foreach (explode("\n", $document) as $line) {
            if (str_starts_with($line, 'User : ')) {
                $blocks[] = [true, substr($line, 7)];
            } elseif (str_starts_with($line, 'Assistant : ')) {
                $blocks[] = [false, substr($line, 12)];
            } elseif ([] !== $blocks) {
                $blocks[\count($blocks) - 1][1] .= "\n".$line;
            }
        }

        $kept = [];

        foreach ($blocks as $i => [$isUser, $text]) {
            if ($isUser || (isset($blocks[$i + 1]) && $blocks[$i + 1][0] && self::isConfirmation($blocks[$i + 1][1]))) {
                $kept[] = $text;
            }
        }

        return mb_strtolower(implode("\n", $kept));
    }

    /** a few words that say yes: only those are trusted to vouch for the assistant's line before them */
    private static function isConfirmation(string $text): bool
    {
        $text = trim($text);

        return 1 === preg_match('/^(?:oui|yes|yep|yeah|exactement|exactly|correct|d[\'’]accord|ok|okay|c[\'’]est ça|that[\'’]s right|tout à fait|absolument)\b/iu', $text)
            && \count(preg_split('/\s+/u', $text) ?: []) <= 4;
    }

    /**
     * A small model reads "(90x190)" as a nine-year-old. Every number in a fact has to be one the
     * user wrote, as digits or as a word; a fact with an invented one is dropped rather than
     * corrected, since the rest of it is probably as unreliable.
     */
    public static function numbersAreGrounded(string $fact, string $userText): bool
    {
        preg_match_all('/\d+/', $fact, $m);

        if ([] === $m[0]) {
            return true;
        }

        preg_match_all('/\d+/', $userText, $written);
        $written = array_map('intval', $written[0]);

        foreach ($m[0] as $number) {
            $number = (int) $number;

            if (\in_array($number, $written, true)) {
                continue;
            }

            $words = self::NUMBER_WORDS[$number] ?? [];

            if ([] !== $words && 1 === preg_match('/\b(?:'.implode('|', $words).')\b/u', $userText)) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function __construct()
    {
    }
}
