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

namespace App\Api\Resource\Cli;

final readonly class CliSessionResource
{
    public function __construct(
        public CliSessionMercureResource $mercure,
        public CliDeviceRefResource $device,
        public CliSessionServerResource $server,
        // only when the request carried X-Ada-Session; absent (not null) otherwise
        public ?CliSessionRefResource $session = null,
    ) {
    }
}
