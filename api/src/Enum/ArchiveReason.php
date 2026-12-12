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

namespace App\Enum;

/** why the machine took a fact out of a theme: what the "recent merges" panel tells the user */
enum ArchiveReason: string
{
    /** another fact already says the same thing */
    case DUPLICATE = 'duplicate';
    /** its content now lives in a fact that gathers it with others */
    case MERGED = 'merged';
    /** a fact that says it more precisely replaced it */
    case SUPERSEDED = 'superseded';
}
