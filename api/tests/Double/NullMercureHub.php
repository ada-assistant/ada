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
 * Test double for the Mercure hub: sends nothing, and keeps what was published for a test to read.
 *
 * Registered in config/services.yaml under when@test: as the default hub
 * so that controllers that publish Mercure updates (rename, delete, …)
 * do not fail when no Mercure server is running.
 */
final class NullMercureHub implements HubInterface
{
    private readonly TokenProviderInterface $tokenProvider;

    /** @var list<array<string, mixed>> */
    private array $events = [];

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
        $decoded = json_decode($update->getData(), true);
        if (\is_array($decoded)) {
            $this->events[] = $decoded;
        }

        return 'null-id';
    }

    /**
     * @return list<array<string, mixed>> the JSON events published so far, of the given type
     */
    public function events(string $type): array
    {
        return array_values(array_filter($this->events, static fn (array $event): bool => $type === ($event['type'] ?? null)));
    }
}
