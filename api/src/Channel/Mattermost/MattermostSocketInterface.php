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

namespace App\Channel\Mattermost;

// the WebSocket of a Mattermost server, reduced to what the gateway needs (and a test can script)
interface MattermostSocketInterface
{
    /**
     * @param array<string, mixed> $frame
     */
    public function send(array $frame): void;

    /**
     * The next frame, or null when none came within the timeout (the connection is still open).
     *
     * @return array<string, mixed>|null
     *
     * @throws \RuntimeException when the connection is lost
     */
    public function receive(float $timeoutSeconds): ?array;

    public function close(): void;
}
