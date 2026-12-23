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

namespace App\Security;

use App\Repository\UserRepository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The creation of the first administrator from the browser. It is open while the instance has no
 * account at all, and asks for a token only someone who reads the server's output can know: without
 * it, whoever reaches a fresh instance first would own it.
 */
class SetupWindow
{
    public const int TTL_SECONDS = 86400;

    private const string KEY = 'setup.token';

    public function __construct(
        private readonly UserRepository $users,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function isOpen(): bool
    {
        return 0 === $this->users->count([]);
    }

    /** a new token replaces the previous one; only its hash is kept */
    public function issueToken(): string
    {
        $token = bin2hex(random_bytes(32));

        $item = $this->cache->getItem(self::KEY);
        $item->set(hash('sha256', $token));
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);

        return $token;
    }

    public function accepts(#[\SensitiveParameter] string $token): bool
    {
        $item = $this->cache->getItem(self::KEY);
        $hash = $item->isHit() ? $item->get() : null;

        return \is_string($hash) && hash_equals($hash, hash('sha256', $token));
    }

    public function forgetToken(): void
    {
        $this->cache->deleteItem(self::KEY);
    }
}
