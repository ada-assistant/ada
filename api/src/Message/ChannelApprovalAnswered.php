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

// the owner answered, in the app or on the web: the buttons of the question are withdrawn
final readonly class ChannelApprovalAnswered
{
    public function __construct(
        public int $approvalId,
        public bool $approved,
    ) {
    }
}
