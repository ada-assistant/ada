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

// an answer in the platform's dialect, already cut to what one message holds
final readonly class RenderedReply
{
    /**
     * @param non-empty-list<string> $chunks
     */
    public function __construct(public array $chunks)
    {
    }
}
