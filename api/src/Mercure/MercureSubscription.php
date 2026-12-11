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

namespace App\Mercure;

/**
 * What `DeviceMercureTokenFactory` mints: a JWT and the exact literal topic strings it authorizes.
 * The hub matches a subscriber's `match` query parameters against the token's `exact` grants by
 * string equality (these topics carry no URL pattern) — a subscriber that does not already know
 * the precise topic string cannot receive anything, so the topics travel next to the token rather
 * than being re-derived by the caller.
 */
final readonly class MercureSubscription
{
    /**
     * @param list<string> $topics
     */
    public function __construct(
        public string $jwt,
        public array $topics,
    ) {
    }
}
