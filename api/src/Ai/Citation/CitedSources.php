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

namespace App\Ai\Citation;

/**
 * Keeps the sources an answer really cites with "[n]". An answer citing none keeps none: what the
 * turn merely read stays in its steps.
 */
final class CitedSources
{
    private const CODE = '/```.*?(?:```|$)|`[^`\n]*`/s';

    /**
     * @template T of array{index: int}
     *
     * @param list<T> $sources
     *
     * @return list<T>
     */
    public static function filter(string $content, array $sources): array
    {
        $text = preg_replace(self::CODE, '', $content) ?? $content;
        if (0 === preg_match_all('/\[(\d{1,3})\]/', $text, $matches)) {
            return [];
        }
        $cited = array_flip(array_map('intval', $matches[1]));

        return array_values(array_filter($sources, static fn ($s): bool => isset($cited[$s['index']])));
    }
}
