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

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The single-use link that ties an account of a messaging app to an Ada account. The token is
 * bound to who wrote to the bot; whoever confirms it, signed in to Ada, is who it gets linked to.
 * It is stored hashed and lives ten minutes, with the message that was waiting for it.
 */
final readonly class ChannelLinkTokens
{
    public const int TTL_SECONDS = 600;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function issue(string $channel, ExternalUser $user, ?InboundEvent $parked = null): string
    {
        // base64url of 32 random bytes: 43 characters, which a Telegram deep link can carry
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $item = $this->cache->getItem($this->key($token));
        $item->set(new PendingChannelLink($channel, $user, $parked));
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);

        return $token;
    }

    public function peek(#[\SensitiveParameter] string $token): ?PendingChannelLink
    {
        $item = $this->cache->getItem($this->key($token));
        $pending = $item->isHit() ? $item->get() : null;

        return $pending instanceof PendingChannelLink ? $pending : null;
    }

    public function consume(#[\SensitiveParameter] string $token): ?PendingChannelLink
    {
        $pending = $this->peek($token);
        if (null !== $pending) {
            $this->cache->deleteItem($this->key($token));
        }

        return $pending;
    }

    private function key(#[\SensitiveParameter] string $token): string
    {
        return 'channel.link.'.hash('sha256', $token);
    }
}
