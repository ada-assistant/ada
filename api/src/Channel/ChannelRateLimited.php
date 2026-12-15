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

// the platform asked to slow down: the delivery goes back in the queue instead of being retried in place
final class ChannelRateLimited extends \RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('The platform asked to wait %d s.', $retryAfterSeconds), 0, $previous);
    }
}
