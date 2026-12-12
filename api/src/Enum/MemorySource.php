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

/** how a souvenir reached the inbox */
enum MemorySource: string
{
    /** the assistant saved it during a conversation (memory_save) */
    case SAVED = 'saved';
    /** the nightly pass read it from a conversation */
    case EXTRACTED = 'extracted';
    /** it came in with an imported file */
    case IMPORTED = 'imported';
    /** the dream pass inferred it from several conversations */
    case DREAMED = 'dreamed';
}
