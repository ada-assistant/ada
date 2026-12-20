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

namespace App\Doctrine;

final class LikePattern
{
    /**
     * `%word%` for a `LIKE :q ESCAPE '!'` over a lowercased column. The wildcards a person may type are
     * escaped with '!' itself: addcslashes() would prefix a backslash, which ESCAPE '!' reads as a literal.
     * LOWER() is ASCII-only on SQLite, so an accented letter only matches case-insensitively on PostgreSQL.
     */
    public static function contains(string $needle): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($needle)).'%';
    }
}
