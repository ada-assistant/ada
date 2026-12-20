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

namespace App\Api\Resource;

/**
 * A scheduled task's result quoted in a user message. The text is third-party content: shown as text.
 */
final readonly class MessageQuoteResource
{
    public function __construct(
        public string $task,
        public string $date,
        public string $text,
    ) {
    }
}
