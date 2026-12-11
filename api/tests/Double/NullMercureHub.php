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

namespace App\Tests\Double;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * Test double for the Mercure hub: discards all published updates.
 *
 * Registered in config/services.yaml under when@test: as the default hub
 * so that controllers that publish Mercure updates (rename, delete, …)
 * do not fail when no Mercure server is running.
 */
final class NullMercureHub implements HubInterface
{
    private readonly TokenProviderInterface $tokenProvider;

    public function __construct()
    {
        $this->tokenProvider = new StaticTokenProvider('test-token');
    }

    public function getUrl(): string
    {
        return 'http://localhost/.well-known/mercure';
    }

    public function getPublicUrl(): string
    {
        return 'http://localhost/.well-known/mercure';
    }

    public function getProvider(): TokenProviderInterface
    {
        return $this->tokenProvider;
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return null;
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::V1;
    }

    public function getCookieName(): string
    {
        return ProtocolVersion::V1->getDefaultCookieName();
    }

    public function publish(Update $update): string
    {
        // No-op: discard the update silently in the test environment.
        return 'null-id';
    }
}
