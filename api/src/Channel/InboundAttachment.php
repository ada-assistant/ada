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

/**
 * A file someone joined to their message, as the platform names it. Nothing here is trusted: the
 * name and the size are what the platform says, the type is read from the bytes once downloaded.
 */
final readonly class InboundAttachment
{
    /**
     * @param string $ref what the platform's adapter needs to fetch the file, opaque to the framework
     */
    public function __construct(
        public string $ref,
        public string $name,
        public ?int $size = null,
    ) {
    }
}
