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

// a tool call of a messaging app conversation waits for its owner: the question goes to its thread
final readonly class ChannelApprovalAsked
{
    public function __construct(public int $approvalId)
    {
    }
}
