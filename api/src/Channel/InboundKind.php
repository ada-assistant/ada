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

namespace App\Channel;

enum InboundKind: string
{
    // something written to Ada
    case MESSAGE = 'message';
    // the click of a button
    case ACTION = 'action';
    // written next to Ada in a thread she already answers in: context, never a turn
    case OBSERVED = 'observed';
}
