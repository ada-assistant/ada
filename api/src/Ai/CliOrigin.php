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

namespace App\Ai;

use App\Entity\DeviceSession;
use App\Entity\UserDevice;

/**
 * What a conversation started from the `ada` CLI brings along: the device that runs its local
 * tools, and the agent definition the CLI owns (its system prompt and the workspace context).
 * `$session` is the running process whose tools serve it.
 */
final readonly class CliOrigin
{
    public function __construct(
        public UserDevice $device,
        public string $prompt,
        public ?string $context = null,
        public ?DeviceSession $session = null,
        // the folder the terminal works in, as the hash the CLI sends
        public ?string $workspaceKey = null,
    ) {
    }
}
