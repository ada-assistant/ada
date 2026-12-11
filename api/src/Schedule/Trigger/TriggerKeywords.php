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

namespace App\Schedule\Trigger;

final class TriggerKeywords
{
    public const int MAX_COUNT = 10;
    public const int MAX_LENGTH = 50;

    /**
     * @return list<string>
     */
    public static function of(mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (!\is_array($raw)) {
            return [];
        }

        $keywords = [];
        foreach ($raw as $keyword) {
            $keyword = \is_string($keyword) ? trim($keyword) : '';
            if ('' !== $keyword) {
                $keywords[mb_strtolower($keyword)] ??= $keyword;
            }
        }

        return array_values($keywords);
    }

    /**
     * true without keywords, else when the text carries at least one of them.
     *
     * @param list<string> $keywords
     */
    public static function match(array $keywords, string $text): bool
    {
        if ([] === $keywords) {
            return true;
        }

        $text = mb_strtolower($text);
        foreach ($keywords as $keyword) {
            if (str_contains($text, mb_strtolower($keyword))) {
                return true;
            }
        }

        return false;
    }
}
