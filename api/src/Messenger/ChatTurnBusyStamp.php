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

namespace App\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

// how many times a turn found its conversation busy and went back to the queue: drives the backoff
final readonly class ChatTurnBusyStamp implements StampInterface
{
    public function __construct(public int $attempt)
    {
    }
}
