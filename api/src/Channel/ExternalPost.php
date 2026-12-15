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

// a message of a thread, read back from the platform as context
final readonly class ExternalPost
{
    public function __construct(
        public string $ref,
        public ExternalUser $author,
        public string $text,
    ) {
    }
}
