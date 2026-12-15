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

// someone on a platform: the id is the platform's, the name is what they chose to show (never an identity)
final readonly class ExternalUser
{
    public function __construct(
        public string $id,
        public string $displayName = '',
    ) {
    }
}
