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

final readonly class SpeechResource
{
    public function __construct(
        // where the audio is served, for an hour
        public string $url,
        // the answer was too long: only its beginning is read
        public bool $truncated,
    ) {
    }
}
