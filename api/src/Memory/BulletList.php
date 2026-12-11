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
 * Splits a "- fact one\n- fact two" blob (the shape a theme's text is typed in)
 * into individual fact lines.
 */
final class BulletList
{
    // a single leading bullet, once — never a minus that belongs to the fact itself ("-40°C")
    private const string BULLET_PATTERN = '/^(?:[-*•])\s+/u';

    /**
     * @return list<string>
     */
    public static function split(string $content): array
    {
        $lines = [];

        foreach (explode("\n", $content) as $line) {
            $fact = trim((string) preg_replace(self::BULLET_PATTERN, '', trim($line), 1));

            if ('' !== $fact) {
                $lines[] = $fact;
            }
        }

        return $lines;
    }
}
