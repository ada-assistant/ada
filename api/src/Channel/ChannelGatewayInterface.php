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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A platform Ada reaches by keeping a connection open (a WebSocket, a long poll): it needs no
 * public URL. One gateway runs in one process of its own (ada:channels:listen).
 */
#[AutoconfigureTag('app.channel_gateway')]
interface ChannelGatewayInterface
{
    public function name(): string;

    /**
     * Blocks until $shouldStop() says so. $emit returns once the event is durably queued: the
     * gateway acknowledges the platform (an envelope, an offset) only after it, so a killed process
     * loses nothing and the platform's re-delivery is absorbed by the dedupe key.
     *
     * @param callable(InboundEvent): void $emit
     * @param callable(): bool             $shouldStop
     */
    public function listen(callable $emit, callable $shouldStop): void;
}
