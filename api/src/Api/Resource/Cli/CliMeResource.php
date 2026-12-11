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

use App\Api\Resource\UsageResource;

final readonly class CliMeResource
{
    public function __construct(
        public CliMeUserResource $user,
        public CliMeDeviceResource $device,
        public CliMeServerResource $server,
        public UsageResource $usage,
    ) {
    }
}
