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

namespace App\Message;

/** a theme's facts were edited: write its note again soon, without waiting for the nightly pass */
final readonly class RefreshMemoryTheme
{
    public function __construct(public int $themeId)
    {
    }
}
