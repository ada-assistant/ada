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

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The platforms an operator set up. Every platform's services exist in the container; only the
 * ones named in the "channels" section of the configuration are ever handed out.
 */
final readonly class ChannelRegistry
{
    /**
     * @param iterable<ChannelAdapterInterface> $adapters
     * @param iterable<ChannelGatewayInterface> $gateways
     * @param iterable<ChannelWebhookInterface> $webhooks
     */
    public function __construct(
        #[AutowireIterator('app.channel_adapter')]
        private iterable $adapters,
        #[AutowireIterator('app.channel_gateway')]
        private iterable $gateways,
        #[AutowireIterator('app.channel_webhook')]
        private iterable $webhooks,
        private ChannelSettingsProvider $settings,
    ) {
    }

    public function isActive(string $name): bool
    {
        return null !== $this->settings->for($name);
    }

    public function adapter(string $name): ?ChannelAdapterInterface
    {
        return $this->find($this->adapters, $name);
    }

    public function gateway(string $name): ?ChannelGatewayInterface
    {
        return $this->find($this->gateways, $name);
    }

    public function webhook(string $name): ?ChannelWebhookInterface
    {
        return $this->find($this->webhooks, $name);
    }

    /**
     * @return list<string> the platforms to keep a connection open to
     */
    public function gatewayNames(): array
    {
        $names = [];
        foreach ($this->gateways as $gateway) {
            if ($this->isActive($gateway->name())) {
                $names[] = $gateway->name();
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @return list<string> the configured names no platform answers to: a typo, or a platform this version does not ship
     */
    public function unknownNames(): array
    {
        $known = [];
        foreach ($this->adapters as $adapter) {
            $known[] = $adapter->name();
        }

        return array_values(array_diff(array_keys($this->settings->all()), $known));
    }

    /**
     * @template T of ChannelAdapterInterface|ChannelGatewayInterface|ChannelWebhookInterface
     *
     * @param iterable<T> $services
     *
     * @return T|null
     */
    private function find(iterable $services, string $name): ?object
    {
        if (!$this->isActive($name)) {
            return null;
        }

        foreach ($services as $service) {
            if ($service->name() === $name) {
                return $service;
            }
        }

        return null;
    }
}
