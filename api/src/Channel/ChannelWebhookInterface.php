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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A platform that calls Ada over HTTP, for its messages or only for the click of a button.
 * POST /webhooks/channels/{name} asks, in this order: verify(), handshake(), parse(), acknowledge().
 */
#[AutoconfigureTag('app.channel_webhook')]
interface ChannelWebhookInterface
{
    public function name(): string;

    // the answer to a platform checking that the URL is ours (a call it signs like any other), or null for an ordinary call
    public function handshake(Request $request): ?Response;

    /**
     * Whether the platform really sent this: a signature over the raw body, a timestamp window, a
     * secret compared in constant time. A platform that signs nothing returns true and relies on
     * what each event carries (the signed data of a button).
     */
    public function verify(Request $request): bool;

    /**
     * @return list<InboundEvent>
     */
    public function parse(Request $request): array;

    public function acknowledge(Request $request): Response;
}
