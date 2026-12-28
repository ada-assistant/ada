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

namespace App\Artifact\Search;

/**
 * Cuts a source into passages of about a page of a paperback, at the end of a paragraph when there is one
 * in reach, else of a line, of a sentence, of a word.
 */
final class PassageSplitter
{
    public const int MAX_CHARS = 1500;

    // a cut is never looked for in the first part of a passage: it would leave crumbs
    private const int MIN_CHARS = 600;
    private const array BREAKS = ["\n\n", "\n", '. ', ' '];

    /**
     * @return list<array{offset: int, content: string}> offsets count characters, not bytes
     */
    public static function split(string $source): array
    {
        $passages = [];
        $length = mb_strlen($source);

        for ($offset = 0; $offset < $length; $offset += $size) {
            $window = mb_substr($source, $offset, self::MAX_CHARS);
            $size = $offset + self::MAX_CHARS < $length ? self::cut($window) : mb_strlen($window);

            $content = trim(mb_substr($window, 0, $size));
            if ('' !== $content) {
                $passages[] = ['offset' => $offset, 'content' => $content];
            }
        }

        return $passages;
    }

    private static function cut(string $window): int
    {
        foreach (self::BREAKS as $break) {
            $at = mb_strrpos($window, $break);
            if (false !== $at && $at >= self::MIN_CHARS) {
                return $at + mb_strlen($break);
            }
        }

        return mb_strlen($window);
    }
}
